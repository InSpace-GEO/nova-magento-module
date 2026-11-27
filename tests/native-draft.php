<?php
use InSpace\Nova\ContentFields;
use InSpace\Nova\DraftWriter;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Cms\Model\PageFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Store\Model\StoreManagerInterface;
use Magento\User\Model\UserFactory;

require '/app/app/bootstrap.php';
// Magento derives non-rewritten storefront links from the current entry script.
$_SERVER['SCRIPT_FILENAME'] = BP.'/pub/index.php';
$services = Bootstrap::create(BP,$_SERVER)->getObjectManager();
$services->get(State::class)->setAreaCode('adminhtml');
$store = $services->get(StoreManagerInterface::class)->getDefaultStoreView();
$base = rtrim($store->getBaseUrl('link',false),'/');
$fixtureUrl = rtrim($store->getBaseUrl('web',false),'/');
if (!in_array($fixtureUrl,['http://127.0.0.1:18753','http://127.0.0.1:18755'],true)) {
    throw new RuntimeException('This test requires a local Magento preview store.');
}
$guestRequest = stream_context_create(['http'=>['header'=>'Host: 127.0.0.1:'.parse_url($fixtureUrl,PHP_URL_PORT)."\r\n",'follow_location'=>0]]);
$pages = $services->get(PageRepositoryInterface::class);
$example = $services->get(PageFactory::class)->create()->getCollection()->addFieldToFilter('identifier','demo-boswand')->getFirstItem();
$example = $pages->getById($example->getId());
$layoutSample = clone $example;
$layoutSample->setTitle('Other title')->setContent('<h2>Other content</h2>');
if (DraftWriter::layoutIdentity($layoutSample) !== DraftWriter::layoutIdentity($example)) { throw new RuntimeException('Editorial copy split the design.'); }
$layoutSample->setData('layout_update_selected','local_alternate_design');
if (DraftWriter::layoutIdentity($layoutSample) === DraftWriter::layoutIdentity($example)) { throw new RuntimeException('Custom layout override lost.'); }
$actor = $services->get(UserFactory::class)->create()->loadByUsername('editor');
$writer = $services->get(DraftWriter::class);
$slug = 'nova-test-'.bin2hex(random_bytes(8));
$dir = sys_get_temp_dir().'/'.$slug;
$delivery = ['id'=>'00000000-0000-4000-8000-000000000001','site_id'=>'00000000-0000-4000-8000-000000000002',
    'client_id'=>'11','domain_id'=>'12','content_item_id'=>'13','version_number'=>1,
    'url_id'=>'100','content_item_version_id'=>'101','source_sha256'=>str_repeat('e',64),
    'language'=>'en-US','url'=>$base.'/'.$slug,'publication_status'=>'draft'];
$original = $example->getContent();
$fields = array_column(ContentFields::discover($original),'text');
$keys = array_keys(ContentFields::discover($original));
$plan = ['scope'=>[[(int)$store->getId()],(int)$example->getId()],
    'values'=>['title'=>'Review page','meta_description'=>'Mapped SEO',$keys[0]=>'A & B {{test}}'],
    'omit_on_create'=>[$keys[2]]];
try {
    $views = [
        1=>['locale'=>'nl_NL','bases'=>['http://example.test/','https://example.test/']],
        2=>['locale'=>'nl_NL','bases'=>['http://example.test/be/','https://example.test/be/']],
    ];
    $route = 'https://example.test/be/advies';
    foreach ([$views,array_reverse($views,true)] as $order) {
        if (DraftWriter::resolveStorePath($route,'nl-nl',[0],$order) !== [2,'advies']
            || DraftWriter::resolveStorePath('https://example.test/belgie/advies','nl-nl',[0],$order) !== [1,'belgie/advies']) {
            throw new RuntimeException('A nested storefront path was assigned to the wrong view.');
        }
    }
    $french = $views;
    $regional = $views + [3=>['locale'=>'nl_BE','bases'=>$views[2]['bases']]];
    if (DraftWriter::resolveStorePath($route,'nl',[0],$views) !== [2,'advies']
        || DraftWriter::resolveStorePath($route,'nl-be',[0],$regional) !== [3,'advies']) {
        throw new RuntimeException('Failed to select the unique Dutch storefront.');
    }
    foreach ([['nl',$regional],['nl-be',$views],['',$views]] as [$language,$available]) {
        try {
            DraftWriter::resolveStorePath($route,$language,[0],$available);
            throw new LogicException('Accepted an ambiguous or mismatched delivery language.');
        } catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'unique store view')) { throw $e; } }
    }
    $french[2]['locale'] = 'fr_BE';
    foreach ([[$views,[1]],[$french,[0]],[$views+[3=>$views[2]],[0]]] as [$available,$scope]) {
        try {
            DraftWriter::resolveStorePath($route,'nl-nl',$scope,$available);
            throw new LogicException('Accepted an out-of-scope, conflicting or ambiguous store view.');
        } catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'unique store view')) { throw $e; } }
    }
    echo "Nested store URLs retained their native identifier, locale and layout scope.\n";
    $id = $writer->create($dir,$delivery,$plan,(string)$actor->getId());
    $draft = $pages->getById($id);
    $expected = str_replace(['<h2>'.$fields[0].'</h2>','<h2>'.$fields[2].'</h2>'],
        ['<h2>A &amp; B &#123;&#123;test&#125;&#125;</h2>',''],$original);
    if ($draft->isActive() || $draft->getIdentifier() !== $slug || $draft->getContent() !== $expected
        || $draft->getTitle() !== 'Review page' || $draft->getMetaDescription() !== 'Mapped SEO'
        || $draft->getPageLayout() !== $example->getPageLayout() || $pages->getById($example->getId())->getContent() !== $original
        || $writer->create($dir,$delivery,$plan,(string)$actor->getId()) !== $id) {
        throw new RuntimeException('Review page data or retry mismatch.');
    }
    $headers = get_headers('http://127.0.0.1'.parse_url($delivery['url'],PHP_URL_PATH),false,$guestRequest);
    if (!preg_match('/^HTTP\/\S+ 404\b/',$headers[0] ?? '')) { throw new RuntimeException('Anonymous storefront did not return 404.'); }
    try {
        $writer->create($dir,['url'=>$base.'/demo-boswand']+$delivery,$plan,(string)$actor->getId());
        throw new LogicException('Accepted an occupied URL.');
    } catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'already in use')) { throw $e; } }
    $anchor = '<a data-href="/keep" title="href=fake >" HREF=\'/old\'>Label</a>';
    $directive = '<a href="{{store url=\'products\'}}">Products</a>';
    $images = '<img data-alt="keep" src="{{media url=\'wysiwyg/first.jpg\'}}" ALT=\'Old &amp; image\'><img src="/second.jpg"/><img src="/third.jpg" alt="Decorative"><picture><source srcset="/wide.jpg"><img src="/small.jpg"></picture>';
    $button = '<a class="action primary" href="/measure"><span>View <strong>instructions</strong></span></a>';
    $images .= '<img src="/placeholder.svg" data-src="/print.jpg" alt="Print"><img data-lazy-src="/detail.jpg" src="/placeholder.svg" alt="Detail">';
    $images .= '<img data-src="/a" data-lazy-src="/b" src="/placeholder.svg"><img data-src="/c" data-srcset="/c 2x">';
    $markup = '<p>Blank heading fixture</p>'.$anchor.$directive.$images.$button
        .'<a href="mailto:team@example.test?subject=Print%20advies&amp;body=Hallo">Mail the team</a>'
        .'<dl><dt>Pattern repeat</dt><dd class="definition">Repeat distance</dd></dl>'
        .'<table><caption>Finishes</caption><tr><th scope="row">Surface</th><td colspan="2">Old care advice</td></tr></table>'
        .'<figure data-content-type="image"><figcaption data-element="caption">Print sample</figcaption></figure>'
        .'<p>Check<em class="accent"> width </em>before <strong>installation</strong>.</p>';
    $blank = $services->get(PageFactory::class)->create()->setIdentifier($slug.'-blank')->setStores([(int)$store->getId()])
        ->setTitle('Fallback title test')->setContentHeading('')->setContent($markup)->setIsActive(true);
    $blank = $pages->save($blank);
    $inventory = ContentFields::discover($markup);
    $links = array_keys(array_filter($inventory, fn ($item) => $item['tag'] === 'a'));
    if (count($links) !== 6) { throw new RuntimeException('Expected three labels, two literal URLs and one email.'); }
    [$label,$url,$directiveLabel,$buttonUrl] = $links;
    if ($inventory[$buttonUrl]['href'] !== '/measure' || $inventory[$buttonUrl]['text'] !== 'View instructions'
        || ContentFields::replace($button, [array_key_first(array_filter(ContentFields::discover($button),fn ($field)=>isset($field['href'])))=>null]) !== str_replace(' href="/measure"','',$button)) {
        throw new RuntimeException('Formatted button URL or omission lost its markup.');
    }
    $alts = array_keys(array_filter($inventory,fn ($item) => $item['tag'] === 'img' && !isset($item['alt'])));
    if (count($alts) !== 8 || $inventory[$alts[0]]['text'] !== 'Old & image') { throw new RuntimeException('Missing native alt text inventory.'); }
    if (ContentFields::replace($markup,[$url=>null]) !== str_replace(" HREF='/old'",'',$markup)
        || ContentFields::replace($markup,[$label=>null]) !== str_replace('>Label<','><',$markup)) {
        throw new RuntimeException('Link omission changed surrounding markup.');
    }
    foreach (['javascript:void(0)','//other.test','{{store}}',"/bad\\path"] as $invalid) {
        if (ContentFields::validLink($invalid)) { throw new RuntimeException('Invalid URL accepted.'); }
    }
    $linkDelivery = ['id'=>'00000000-0000-4000-8000-000000000003','url'=>$base.'/'.$slug.'-links']+$delivery;
    $linkPlan = ['scope'=>[[(int)$store->getId()],(int)$blank->getId()],
        'values'=>[$url=>'https://example.org/search?a=1&b=2',$label=>'Find & compare',$directiveLabel=>'Catalog'],'omit_on_create'=>[]];
    $linkPlan['values'] += [$alts[0]=>'First & second',$alts[1]=>'New "description"',$buttonUrl=>'/guide?size=1&shape=2'];
    $email = $links[5];
    if (!str_starts_with($email,'link_email_') || ContentFields::replace($markup,[$email=>null]) !==
        str_replace(' href="mailto:team@example.test?subject=Print%20advies&amp;body=Hallo"','',$markup)) {
        throw new RuntimeException('Omitting an email changed its label or adjacent markup.');
    }
    $sources = array_keys(array_filter($inventory,fn ($item) => $item['tag'] === 'img' && isset($item['alt'])));
    if (count($sources) !== 5) { throw new RuntimeException('Expected three plain image URLs and two lazy sources.'); }
    $linkPlan['values'][$sources[3]] = '/print-large.jpg';
    $linkPlan['omit_on_create'][] = $sources[4];
    $linkPlan['values'][$sources[0]] = '/new.jpg?w=2&h=3';
    $linkPlan['omit_on_create'][] = $sources[2];
    $linkPlan['values'][$email] = 'print+advies@example.test';
    $linkPlan['omit_on_create'][] = $alts[2];
    $caption = array_key_first(array_filter($inventory,fn ($field) => $field['tag'] === 'figcaption'));
    if (!$caption || ContentFields::templateLabels($inventory)[$caption] !== 'Image caption 1'
        || ContentFields::replace($markup,[$caption=>null]) !== str_replace('<figcaption data-element="caption">Print sample</figcaption>','',$markup)) {
        throw new RuntimeException('Image caption discovery or omission changed the figure.');
    }
    $linkPlan['values'][$caption] = 'Print & colour';
    $term = array_key_first(array_filter($inventory,fn ($field) => $field['tag'] === 'dt'));
    $definition = array_key_first(array_filter($inventory,fn ($field) => $field['tag'] === 'dd'));
    if (!$term || !$definition || ContentFields::templateLabels($inventory)[$definition] !== 'Definition description 1') {
        throw new RuntimeException('Missing definition list destinations.');
    }
    $linkPlan['values'][$term] = 'Repeat & trim';
    $linkPlan['omit_on_create'][] = $definition;
    $tableFields = array_column($inventory,'tag');
    foreach (['caption','th','td'] as $tag) {
        if (!in_array($tag,$tableFields,true)) { throw new RuntimeException('Missing table field: '.$tag); }
    }
    $tableCell = array_key_first(array_filter($inventory,fn ($field) => $field['tag'] === 'td'));
    $tableHeader = array_key_first(array_filter($inventory,fn ($field) => $field['tag'] === 'th'));
    $linkPlan['values'][$tableHeader] = 'Finish & texture';
    $linkPlan['omit_on_create'][] = $tableCell;
    $inline = array_search('width',array_map(fn ($field)=>$field['text'],$inventory),true);
    $omittedInline = array_search('installation',array_map(fn ($field)=>$field['text'],$inventory),true);
    $linkPlan['values'][$inline] = 'height & width';
    $linkPlan['omit_on_create'][] = $omittedInline;
    $linkDraft = $pages->getById($writer->create($dir,$linkDelivery,$linkPlan,(string)$actor->getId()));
    $expectedLinks = str_replace(['/old','>Label<','>Products<'],
        ['https://example.org/search?a=1&amp;b=2','>Find &amp; compare<','>Catalog<'],$markup);
    $expectedLinks = str_replace(['Old &amp; image','<img src="/second.jpg"','alt="Decorative"'],
        ['First &amp; second','<img alt="New &quot;description&quot;" src="/second.jpg"','alt=""'],$expectedLinks);
    $expectedLinks = str_replace(['"{{media url=\'wysiwyg/first.jpg\'}}"',' src="/third.jpg"'],['"/new.jpg?w=2&amp;h=3"',''],$expectedLinks);
    $expectedLinks = str_replace(['data-src="/print.jpg"',' data-lazy-src="/detail.jpg"'],['data-src="/print-large.jpg"',''],$expectedLinks);
    $expectedLinks = str_replace('href="/measure"','href="/guide?size=1&amp;shape=2"',$expectedLinks);
    $expectedLinks = str_replace('mailto:team@example.test','mailto:print%2Badvies@example.test',$expectedLinks);
    $expectedLinks = str_replace(['>Pattern repeat<','>Repeat distance<'],['>Repeat &amp; trim<','><'],$expectedLinks);
    $expectedLinks = str_replace('>Print sample<','>Print &amp; colour<',$expectedLinks);
    $expectedLinks = str_replace(['>Surface<','>Old care advice<'],['>Finish &amp; texture<','><'],$expectedLinks);
    $expectedLinks = str_replace(['> width <','<strong>installation</strong>'],['> height &amp; width <',''],$expectedLinks);
    if ($linkDraft->isActive() || $linkDraft->getContent() !== $expectedLinks || $pages->getById($blank->getId())->getContent() !== $markup) {
        throw new RuntimeException('Link draft or source markup mismatch.');
    }
    echo "Link label and URL draft writes, omissions and directive preservation passed\n";
    $cards = '<section><a href="/measure">Read more</a></section><section><a href="/install">Read more</a></section>';
    $cardFields = ContentFields::discover($cards);
    $installUrl = array_search('/install',array_map(fn ($field) => $field['href'] ?? null,$cardFields),true);
    $installText = str_replace('link_url_','link_text_',$installUrl);
    if (ContentFields::replace($cards,[$installText=>'Installation',$installUrl=>'/guide']) !==
        '<section><a href="/measure">Read more</a></section><section><a href="/guide">Installation</a></section>') {
        throw new RuntimeException('Changed a sibling link with the same visible label.');
    }
    $positional = '<p>Remove</p><p>Keep</p><p>Map</p>';
    $paths = array_keys(ContentFields::discover($positional));
    $builder = '<div>Theme copy</div><div data-content-type="text" data-element="main" class="intro">Before <strong>bold</strong> after</div>'
        .'<div data-element="main" data-content-type="text">Optional</div><blockquote>Quote</blockquote>';
    $builderFields = array_map(fn ($field)=>$field['text'],ContentFields::discover($builder));
    $builderKeys = array_flip($builderFields);
    if (isset($builderKeys['Theme copy']) || count($builderFields) !== 5
        || ContentFields::replace($builder,[$builderKeys['Before']=>'Start',$builderKeys['bold']=>'emphasis',
            $builderKeys['after']=>'finish',$builderKeys['Optional']=>null,$builderKeys['Quote']=>'Citation'])
            !== strtr($builder,['Before'=>'Start','bold'=>'emphasis','after'=>'finish','Optional'=>'','Quote'=>'Citation'])) {
        throw new RuntimeException('Page Builder text discovery or replacement changed the native layout.');
    }
    $mixed = '<p data-note="x > y">A &amp; B <strong>old</strong> tail</p><p>{{block name="demo"}}<em>fixed</em></p>';
    $parts = array_map(fn ($field)=>$field['text'],ContentFields::discover($mixed));
    $lead = array_search('A & B',$parts,true);
    $bold = array_search('old',$parts,true);
    $tail = array_search('tail',$parts,true);
    if (!$lead || !$bold || !$tail || in_array('{{block name="demo"}}',$parts,true)) { throw new RuntimeException('Mixed paragraph discovery failed.'); }
    $changes = [$lead=>'First',$bold=>null,$tail=>'Final'];
    $targets = ContentFields::createdTargets($mixed,$changes);
    $written = ContentFields::replace($mixed,$changes);
    if (ContentFields::replace($written,[$targets[$lead]=>'Start',$targets[$tail]=>'End']) !==
        '<p data-note="x > y">Start <strong></strong> End</p><p>{{block name="demo"}}<em>fixed</em></p>'
        || ContentFields::replace($mixed,[$lead=>null]) !== str_replace('A &amp; B','',$mixed)) {
        throw new RuntimeException('Mixed text omission or an adjacent update changed the wrong bytes.');
    }
    $projected = ContentFields::createdTargets($positional,[$paths[0]=>null,$paths[2]=>'First version']);
    $after = ContentFields::replace($positional,[$paths[0]=>null,$paths[2]=>'First version']);
    if (ContentFields::replace($after,[$projected[$paths[2]]=>'Second version']) !== '<p>Keep</p><p>Second version</p>') {
        throw new RuntimeException('Omitting an earlier sibling moved the update to the wrong paragraph.');
    }
    $next = ['id'=>'00000000-0000-4000-8000-000000000005','content_item_version_id'=>'102','version_number'=>2,
        'source_sha256'=>str_repeat('b',64)]+$linkDelivery;
    $nextPlan = ['values'=>[$url=>'/new-location',$label=>'Updated label',$alts[1]=>'Updated description',$buttonUrl=>'/new-guide']]+$linkPlan;
    $nextPlan['values'][$sources[3]] = '/print-final.jpg';
    $nextPlan['values'][$sources[0]] = '/updated.jpg';
    $nextPlan['values'][$inline] = 'depth';
    $nextPlan['values'][$email] = 'updates@example.test';
    $linkDraft->setContent(str_replace('<strong>instructions</strong>','<em>editorial advice</em>',$linkDraft->getContent()).'<aside>Keep this</aside>');
    $pages->save($linkDraft);
    if ($writer->create($dir,$next,$nextPlan,(string)$actor->getId(),true) !== (string)$linkDraft->getId()) {
        throw new RuntimeException('Updating rich page content changed the native ID.');
    }
    $linkDraft = $pages->getById($linkDraft->getId());
    $updated = str_replace(['https://example.org/search?a=1&amp;b=2','Find &amp; compare','New &quot;description&quot;'],
        ['/new-location','Updated label','Updated description'],$expectedLinks).'<aside>Keep this</aside>';
    $updated = str_replace(['/guide?size=1&amp;shape=2','<strong>instructions</strong>'],['/new-guide','<em>editorial advice</em>'],$updated);
    $updated = str_replace('/print-large.jpg','/print-final.jpg',$updated);
    $updated = str_replace('/new.jpg?w=2&amp;h=3','/updated.jpg',$updated);
    $updated = str_replace('> height &amp; width <','> depth <',$updated);
    $updated = str_replace('mailto:print%2Badvies@example.test','mailto:updates@example.test',$updated);
    if ($linkDraft->getContent() !== $updated) { throw new RuntimeException('A link or alt update changed unrelated source bytes.'); }
    $linkDraft->setContent(str_replace('Updated label','An editor changed this',$updated));
    $pages->save($linkDraft);
    try {
        $writer->create($dir,['id'=>'00000000-0000-4000-8000-000000000006','version_number'=>3,'content_item_version_id'=>'103']+$next,
            $nextPlan,(string)$actor->getId(),true);
        throw new LogicException('Updated a changed native element without review.');
    } catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'needs review')) { throw $e; } }
    echo "Mapped links and image descriptions updated in place; omitted siblings and later editor changes were preserved.\n";
    $html = file_get_contents('http://127.0.0.1'.parse_url($delivery['url'],PHP_URL_PATH).'-blank',false,
        $guestRequest);
    $document = new DOMDocument();
    $document->loadHTML($html,LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
    if (!str_contains($document->textContent,'Blank heading fixture')) { throw new RuntimeException('Blank heading fixture did not render.'); }
    $titles = (new DOMXPath($document))->query('//main//*[contains(concat(" ",normalize-space(@class)," ")," page-title ")]');
    foreach ($titles as $title) {
        if (trim($title->textContent) !== '') { throw new RuntimeException('The fixture theme uses a visible fallback heading.'); }
    }
    echo "The storefront rendered no visible content heading for the empty field.\n";
    // Capturing a disabled CMS page must preserve its saved markup and never enable the example.
    $blank->setIsActive(false);
    $pages->save($blank);
    $linkPlan['example'] = DraftWriter::captureExample($blank);
    if ($pages->getById($blank->getId())->isActive()) { throw new RuntimeException('Capturing the disabled design changed its visibility.'); }
    $pages->delete($blank);
    unset($blank);
    $frozenDelivery = ['id'=>'00000000-0000-4000-8000-000000000004','url'=>$base.'/'.$slug.'-frozen']+$delivery;
    $frozenDraft = $pages->getById($writer->create($dir,$frozenDelivery,$linkPlan,(string)$actor->getId(),true));
    if ($frozenDraft->getContent() !== $expectedLinks || $frozenDraft->getTitle() !== 'Fallback title test') {
        throw new RuntimeException('Deleted example changed the synchronized design.');
    }
    echo "Stored design created a verified review page after the example was deleted\n";
    echo "Disabled page creation, heading and SEO mapping, omission, directive preservation, replay, collision and guest visibility passed\n";
} finally {
    if (isset($frozenDraft) && !$frozenDraft->isActive() && $frozenDraft->getIdentifier() === $slug.'-frozen') { $pages->delete($frozenDraft); }
    if (isset($linkDraft) && !$linkDraft->isActive() && $linkDraft->getIdentifier() === $slug.'-links') { $pages->delete($linkDraft); }
    if (isset($blank) && $blank->getId() && $blank->getIdentifier() === $slug.'-blank') { $pages->delete($blank); }
    if (isset($draft) && !$draft->isActive() && $draft->getIdentifier() === $slug) { $pages->delete($draft); }
    foreach (glob($dir.'/*') as $path) { unlink($path); }
    if (is_dir($dir)) { rmdir($dir); }
}
