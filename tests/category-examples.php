<?php
use InSpace\Nova\CategoryExamples;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Store\Model\StoreManagerInterface;

require '/app/app/bootstrap.php';
$_SERVER['SCRIPT_FILENAME'] = BP.'/pub/index.php';
$services = Bootstrap::create(BP,$_SERVER)->getObjectManager();
$services->get(State::class)->setAreaCode('adminhtml');
$store = $services->get(StoreManagerInterface::class)->getDefaultStoreView();
if (parse_url($store->getBaseUrl(),PHP_URL_PORT) !== 18753) { throw new RuntimeException('Local preview store required.'); }
$examples = $services->get(CategoryExamples::class);
$id = (int)$store->getId();
foreach (['demo-bosmotieven'=>'Bosmotieven','demo-etalagegids'=>'Etalagegids'] as $key=>$name) {
    $items = $examples->search($id,$key);
    if ($items['more'] || count($items['categories']) !== 1 || $items['categories'][0]['name'] !== $name || $items['categories'][0]['path'] !== $key.'.html') {
        throw new RuntimeException('Could not find the expected category by URL key.');
    }
    $example = $examples->describe($id,$items['categories'][0]['id']);
    if ($example['values']['name'] !== $name || $example['request_path'] !== $key.'.html') {
        throw new RuntimeException('Unexpected native category name or storefront path: '.json_encode($example));
    }
    if ($name === 'Etalagegids' && (!$example['landing_block_id'] || $example['page_layout'] !== '1column'
        || $example['values']['meta_title'] !== 'Een seizoensetalage inrichten'
        || str_contains($example['values']['description'],'Werk met drie hoogtes'))) {
        throw new RuntimeException('The landing category must distinguish its own fields from the shared CMS block.');
    }
}
$nested = $examples->search($id,'Okergeel')['categories'][0];
$nested = $examples->describe($id,$nested['id']);
foreach ([$nested['request_path'],'/'.$nested['request_path']] as $searchPath) {
    $matches = $examples->search($id,$searchPath);
    if (array_column($matches['categories'],'id') !== [$nested['id']] || $matches['more']) {
        throw new RuntimeException('Could not select the nested category by the path shown in the example picker.');
    }
}
$route = $examples->siblingRoute($nested);
$storePath = parse_url($store->getBaseUrl('link',false),PHP_URL_PATH) ?: '/';
if ($route !== ['path_prefix'=>$storePath.'demo-kleurcollectie/','installation_path'=>$storePath]
    || $examples->siblingRoute($example) !== null
    || $examples->siblingRoute(['request_path'=>'foreign/example.html']+$nested) !== null) {
    throw new RuntimeException('Unexpected category route or root path: '.json_encode([$route,$nested['request_path']]));
}
echo "Nested category prefix, installation path, root and unowned rewrite checks passed.\n";
try {
    $examples->describe($id,(int)$store->getRootCategoryId());
    throw new LogicException('The store root appeared as an editable category.');
} catch (InvalidArgumentException $expected) {}
echo "Store-scoped category lookup, native paths, SEO and shared block ownership passed.\n";

$actor = $services->get(\Magento\User\Model\UserFactory::class)->create()->loadByUsername('editor');
$slug = 'nova-category-test-'.bin2hex(random_bytes(8));
$base = rtrim($store->getBaseUrl('link',false),'/');
$scope = ['catalog_category',$id,$example['page_layout'],$example['display_mode'],$example['landing_block_id'],$example['id']];
$plan = ['scope'=>$scope,'example'=>$example,'values'=>['name'=>'Seizoensadvies','description'=>'Lees A & B'],
    'omit_on_create'=>['meta_description']];
$delivery = ['id'=>'00000000-0000-4000-8000-000000000001','site_id'=>'00000000-0000-4000-8000-000000000002',
    'client_id'=>'11','domain_id'=>'12','url_id'=>'13','content_item_id'=>'14','content_item_version_id'=>'15',
    'source_sha256'=>str_repeat('a',64),'version_number'=>1,'language'=>'en-US','url'=>$base.'/'.$slug.'.html','publication_status'=>'draft'];
$writer = $services->get(\InSpace\Nova\DraftWriter::class);
$directory = sys_get_temp_dir().'/'.$slug;
$categoryId = $writer->create($directory,$delivery,$plan,(string)$actor->getId());
$repository = $services->get(\Magento\Catalog\Api\CategoryRepositoryInterface::class);
try {
    $draft = $repository->get($categoryId,$id);
    if ($draft->getIsActive() || $draft->getName() !== 'Seizoensadvies' || $draft->getDescription() !== 'Lees A &amp; B'
        || (string)$draft->getMetaDescription() !== '' || $draft->getMetaTitle() !== $example['values']['meta_title']
        || (int)$draft->getLandingPage() !== $example['landing_block_id'] || $draft->getPageLayout() !== '1column'
        || $categoryId !== $writer->create($directory,$delivery,$plan,(string)$actor->getId())) {
        throw new RuntimeException('Category draft, omitted field, layout or replay mismatch.');
    }
    $headers = get_headers('http://127.0.0.1'.parse_url($delivery['url'],PHP_URL_PATH),false,
        stream_context_create(['http'=>['header'=>"Host: 127.0.0.1:18753\r\n",'follow_location'=>0]]));
    if (!preg_match('/^HTTP\/\S+ 404\b/',$headers[0] ?? '')) { throw new RuntimeException('Anonymous storefront exposed the inactive category.'); }
    try {
        $writer->create($directory,['url'=>$base.'/demo-etalagegids.html']+$delivery,$plan,(string)$actor->getId());
        throw new LogicException('Accepted the existing category.');
    } catch (\InSpace\Nova\DestinationOccupied $expected) {}
    $revision = ['version_number'=>2,'content_item_version_id'=>'16','id'=>'00000000-0000-4000-8000-000000000007']+$delivery;
    $revised = ['values'=>['description'=>'Concept bijgewerkt']]+$plan;
    if ($writer->create($directory,$revision,$revised,(string)$actor->getId(),true,false,false,$active) !== $categoryId || $active) {
        throw new RuntimeException('Updating a draft changed its identity or enabled it.');
    }
    echo "Inactive native category, field mapping, omission, layout, replay and collision checks passed.\n";
} finally {
    $cleanup = $repository->get($categoryId,0);
    if (!$cleanup->getIsActive() && $cleanup->getUrlKey() === $slug) {
        $registry = $services->get(\Magento\Framework\Registry::class);
        $registry->register('isSecureArea',true,true);
        $repository->delete($cleanup);
    }
}

$slug = 'nova-live-category-'.bin2hex(random_bytes(8));
$delivery['url'] = $base.'/'.$slug.'.html';
$delivery['publication_status'] = 'publish';
$delivery['url_family'] = ['url_group_id'=>'55','primary_url_id'=>$delivery['url_id'],'primary_language'=>'en-US','primary_url'=>$delivery['url']];
try {
    $writer->create($directory,$delivery,$plan,(string)$actor->getId());
    throw new LogicException('Published without opt-in.');
} catch (RuntimeException $expected) {
    if ($expected->getMessage() !== 'Delivery requires a different publication policy.') { throw $expected; }
}
$categoryId = $writer->create($directory,$delivery,$plan,(string)$actor->getId(),false,true,false,$active);
try {
    $categoryResource = $services->get(\Magento\Catalog\Model\ResourceModel\Category::class);
    $readActive = static fn(int $storeId) => $categoryResource->getAttributeRawValue($categoryId,'is_active',$storeId);
    if (!$active || !$readActive($id) || $readActive(0)
        || $categoryId !== $writer->create($directory,$delivery,$plan,(string)$actor->getId(),false,true)) {
        throw new RuntimeException('Wrong stored visibility or identity after category publication.');
    }
    $alternate = ['url_family'=>['url_group_id'=>'56']+$delivery['url_family']]+$delivery;
    try {
        $writer->create($directory,$alternate,$plan,(string)$actor->getId(),false,true);
        throw new LogicException('Moved the original category between URL families.');
    } catch (RuntimeException $expected) { if (!str_contains($expected->getMessage(),'another URL family')) { throw $expected; } }
    $otherUrl = $base.'/'.$slug.'-other.html';
    $other = ['url'=>$otherUrl,'url_id'=>'31','url_family'=>['primary_url_id'=>'31','primary_url'=>$otherUrl]+$delivery['url_family']]+$delivery;
    try {
        $writer->create($directory,$other,$plan,(string)$actor->getId(),false,true);
        throw new LogicException('Created a second original category for the same family.');
    } catch (RuntimeException $expected) { if (!str_contains($expected->getMessage(),'another original')) { throw $expected; } }
    foreach ([['primary_url_id'=>'31'],['primary_language'=>'nl'],['primary_url'=>$otherUrl]] as $changed) {
        $invalid = ['url_family'=>$changed+$delivery['url_family']]+$delivery;
        try {
            $writer->create($directory,$invalid,$plan,(string)$actor->getId(),false,true);
            throw new LogicException('Accepted a mismatched primary category.');
        } catch (RuntimeException $expected) {
            if (!str_contains($expected->getMessage(),'linked Magento') && !str_contains($expected->getMessage(),'original URL differs')) { throw $expected; }
        }
    }
    $body = file_get_contents('http://127.0.0.1/'.$slug.'.html',false,
        stream_context_create(['http'=>['header'=>"Host: 127.0.0.1:18753\r\n",'follow_location'=>0]]));
    if (!preg_match('/^HTTP\/\S+ 200\b/',$http_response_header[0] ?? '') || !str_contains($body,'Seizoensadvies')) {
        throw new RuntimeException('Published category is missing from the anonymous storefront.');
    }
    $edited = $services->get(\Magento\Catalog\Model\CategoryFactory::class)->create()->setStoreId($id);
    $categoryResource->load($edited,$categoryId);
    $edited->setMetaDescription('Editorial SEO');
    $categoryResource->save($edited);
    $next = ['version_number'=>2,'content_item_version_id'=>'16','id'=>'00000000-0000-4000-8000-000000000009',
        'publication_status'=>'draft','source_sha256'=>str_repeat('b',64)]+$delivery;
    $nextPlan = ['values'=>['name'=>'Nieuw seizoensadvies']]+$plan;
    try {
        $writer->create($directory,$next,$nextPlan,(string)$actor->getId(),true,true,false);
        throw new LogicException('Updated a live category without permission.');
    } catch (RuntimeException $expected) {
        if ($expected->getMessage() !== 'This connection does not allow live category updates.') { throw $expected; }
    }
    foreach ([$next,$next] as $attempt) {
        $result = $writer->create($directory,$attempt,$nextPlan,(string)$actor->getId(),true,true,true,$active);
        if (!$active || $result !== $categoryId || $categoryResource->getAttributeRawValue($categoryId,'name',$id) !== 'Nieuw seizoensadvies'
            || $categoryResource->getAttributeRawValue($categoryId,'name',0) !== 'Seizoensadvies'
            || $categoryResource->getAttributeRawValue($categoryId,'meta_description',$id) !== 'Editorial SEO') {
            throw new RuntimeException('Category update changed native identity, visibility, default name or editorial SEO.');
        }
    }
    foreach ([$delivery,['content_item_id'=>'177','version_number'=>3]+$next] as $invalid) {
        try {
            $writer->create($directory,$invalid,$nextPlan,(string)$actor->getId(),true,true,true);
            throw new LogicException('Accepted a stale or foreign category delivery.');
        } catch (RuntimeException $expected) {
            if (!str_contains($expected->getMessage(),'stale') && !str_contains($expected->getMessage(),'reservation')) { throw $expected; }
        }
    }
    echo "Store-scoped category update, live permissions, replay, editor metadata and stale/foreign delivery checks passed.\n";
    echo "Opt-in publication, store-view isolation, replay and anonymous category URL passed.\n";
} finally {
    $repository->delete($repository->get($categoryId,0));
}

unset($delivery['url_family'],$next['url_family']);
$rich = $examples->search($id,'demo-kleurcollectie')['categories'][0];
$design = $examples->describe($id,$rich['id']);
$html = $design['values']['description'];
$nodes = \InSpace\Nova\ContentFields::discover($html);
$heading = array_search('H2 heading 1',\InSpace\Nova\ContentFields::templateLabels($nodes),true);
$paragraph = array_search('Paragraph 1',\InSpace\Nova\ContentFields::templateLabels($nodes),true);
$link = array_search('Link 1 URL',\InSpace\Nova\ContentFields::templateLabels($nodes),true);
if (!$heading || !$paragraph || !$link) { throw new RuntimeException('Missing category elements.'); }
$slug = 'nova-rich-category-'.bin2hex(random_bytes(8));
$delivery['url'] = $base.'/'.$slug.'.html';
$scope = ['catalog_category',$id,$design['page_layout'],$design['display_mode'],$design['landing_block_id'],$design['id']];
$plan = ['scope'=>$scope,'example'=>$design,'values'=>[$heading=>'Nieuwe collectie',$link=>'/advies'],'omit_on_create'=>[$paragraph]];
$advice = array_key_first(array_filter($design['attributes'] ?? [],fn($field)=>$field['code'] === 'nova_demo_design_advice'));
if (!$advice) { throw new RuntimeException('The native Kleuradvies attribute was not discovered.'); }
if ($design['attributes'][$advice]['text'] !== 'Bekijk een kleurstaal bij het raam.') { throw new RuntimeException('Wrong store-view example.'); }
$plan['values'][$advice] = 'Kies een staaltje voor de woonkamer.';
$social = array_key_first(array_filter($design['attributes'],fn($field)=>$field['code'] === 'nova_demo_share_summary'));
if (!$social) { throw new RuntimeException('Missing native social description fixture.'); }
$plan['values'][$social] = 'Advies over kleur & licht.';
$categoryId = $writer->create($directory,$delivery,$plan,(string)$actor->getId(),true,true);
try {
    $resource = $services->get(\Magento\Catalog\Model\ResourceModel\Category::class);
    $public = file_get_contents('http://127.0.0.1/'.basename($delivery['url']),false,
        stream_context_create(['http'=>['header'=>"Host: 127.0.0.1:18753\r\n",'follow_location'=>0]]));
    if (!str_contains($public,'<p>Kies een staaltje voor de woonkamer.</p>')
        || $resource->getAttributeRawValue($categoryId,'nova_demo_design_advice',0)) {
        throw new RuntimeException('Custom category value did not render exclusively in its destination view.');
    }
    $document = new DOMDocument();
    $document->loadHTML($public,LIBXML_NOERROR|LIBXML_NOWARNING);
    if ((new DOMXPath($document))->evaluate('string(/html/head/meta[@property="og:description"]/@content)') !== $plan['values'][$social]) {
        throw new RuntimeException('The mapped custom description was missing from the public category head.');
    }
    $stored = (string)$resource->getAttributeRawValue($categoryId,'description',$id);
    if (!str_contains($stored,'<h2>Nieuwe collectie</h2>') || !str_contains($stored,'href="/advies"') || str_contains($stored,'Vergelijk twee')) {
        throw new RuntimeException('Category element mapping or omission failed.');
    }
    $edited = $services->get(\Magento\Catalog\Model\CategoryFactory::class)->create()->setStoreId($id);
    $resource->load($edited,$categoryId);
    $edited->setDescription($stored.'<aside>Van de redactie</aside>');
    $resource->save($edited);
    if ($writer->create($directory,$delivery,$plan,(string)$actor->getId(),true,true) !== $categoryId) {
        throw new RuntimeException('An independent description edit prevented a completed delivery replay.');
    }
    $plan['values'][$heading] = 'Zomercollectie';
    $plan['values'][$advice] = 'Vergelijk beide stalen in de avond.';
    $next['url'] = $delivery['url'];
    $writer->create($directory,$next,$plan,(string)$actor->getId(),true,true,true);
    $expected = str_replace('Nieuwe collectie','Zomercollectie',$edited->getDescription());
    if ((string)$resource->getAttributeRawValue($categoryId,'description',$id) !== $expected ||
        $resource->getAttributeRawValue($categoryId,'nova_demo_design_advice',$id) !== $plan['values'][$advice]) {
        throw new RuntimeException('Category element update changed surrounding editorial markup.');
    }
    $resource->load($edited,$categoryId);
    $edited->setDescription($expected.'<aside>Tweede redactionele wijziging</aside>');
    $resource->save($edited);
    if ($writer->create($directory,$next,$plan,(string)$actor->getId(),true,true,true) !== $categoryId) {
        throw new RuntimeException('Could not recognize the completed update after a sibling edit.');
    }
    $edited->setDescription(str_replace('Zomercollectie','Redactionele titel',$edited->getDescription()));
    $resource->save($edited);
    try { $writer->create($directory,$next,$plan,(string)$actor->getId(),true,true,true); throw new LogicException('Accepted a changed mapped heading on replay.'); }
    catch (RuntimeException $error) { if (!str_contains($error->getMessage(),'mapped category element changed')) { throw $error; } }
    echo "Formatted category heading, link URL, omitted paragraph and independent editorial changes passed.\n";
} finally { $repository->delete($repository->get($categoryId,0)); }

$blankDelivery = ['url'=>$base.'/'.$slug.'-blank.html','publication_status'=>'draft'] + $delivery;
$blankPlan = ['values'=>['name'=>'Kleuradvies op aanvraag'],'omit_on_create'=>[$advice]] + $plan;
$blankId = $writer->create($directory,$blankDelivery,$blankPlan,(string)$actor->getId());
try {
    if ((string)$repository->get($blankId,$id)->getData('nova_demo_design_advice') !== ''
        || $writer->create($directory,$blankDelivery,$blankPlan,(string)$actor->getId()) !== $blankId) {
        throw new RuntimeException('Omitting the custom category field failed or replay created a second category.');
    }
    $editorCopy = $services->get(\Magento\Catalog\Model\CategoryFactory::class)->create()->setStoreId($id);
    $resource->load($editorCopy,$blankId);
    if ($editorCopy->getData('nova_demo_share_summary') !== $design['attributes'][$social]['text']) {
        throw new RuntimeException('A missing optional delivery value did not inherit its example on creation.');
    }
    $editorCopy->setData('nova_demo_design_advice','Advies van de winkel.');
    $editorCopy->setData('nova_demo_share_summary','Beschrijving van de redactie.');
    $editorCopy->setMetaDescription('SEO van de redactie.');
    $resource->save($editorCopy);
    foreach ([$blankDelivery,['version_number'=>2,'content_item_version_id'=>'102','id'=>'00000000-0000-4000-8000-000000000102']+$blankDelivery] as $attempt) {
        if ($writer->create($directory,$attempt,$blankPlan,(string)$actor->getId()) !== $blankId) {
            throw new RuntimeException('A retry or newer delivery replaced the edited draft.');
        }
        $resource->load($editorCopy,$blankId);
        if ($editorCopy->getData('nova_demo_design_advice') !== 'Advies van de winkel.' ||
            $editorCopy->getData('nova_demo_share_summary') !== 'Beschrijving van de redactie.' ||
            $editorCopy->getMetaDescription() !== 'SEO van de redactie.') {
            throw new RuntimeException('Reprocessing changed an omitted or unsupplied custom attribute.');
        }
    }
    $stalePlan = $blankPlan;
    $stalePlan['example']['attributes'] = ['attribute:varchar:0:nova_demo_design_advice'=>$design['attributes'][$advice]];
    try { $writer->create($directory,$blankDelivery,$stalePlan,(string)$actor->getId()); throw new LogicException('Accepted a replaced category attribute.'); }
    catch (RuntimeException $error) { if (!str_contains($error->getMessage(),'attribute changed')) { throw $error; } }
    echo "Store-view custom category text, storefront rendering, update, omission, replay and replaced attribute checks passed.\n";
} finally { $repository->delete($repository->get($blankId,0)); }

$sample = $examples->search($id,'demo-proefdrukken')['categories'][0];
$design = $examples->describe($id,$sample['id']);
$labels = \InSpace\Nova\ContentFields::templateLabels(\InSpace\Nova\ContentFields::discover($design['values']['description']));
$image = array_search('Image URL 1',$labels,true);
$alt = array_search('Image description 1',$labels,true);
if (!$image || !$alt) { throw new RuntimeException('Missing category image fields.'); }
$slug = 'nova-category-image-'.bin2hex(random_bytes(8));
$delivery['url'] = $base.'/'.$slug.'.html';
$scope = ['catalog_category',$id,$design['page_layout'],$design['display_mode'],$design['landing_block_id'],$design['id']];
$plan = ['scope'=>$scope,'example'=>$design,'values'=>[$image=>'/static/frontend/Magento/luma/en_US/images/logo.svg'],'omit_on_create'=>[$alt]];
$categoryId = $writer->create($directory,$delivery,$plan,(string)$actor->getId(),true,true);
try {
    $guest = new DOMDocument();
    $guest->loadHTML(file_get_contents('http://127.0.0.1/'.$slug.'.html',false,
        stream_context_create(['http'=>['header'=>"Host: 127.0.0.1:18753\r\n",'follow_location'=>0]])),LIBXML_NOERROR|LIBXML_NOWARNING);
    $imageNode = (new DOMXPath($guest))->query('//*[contains(concat(" ",normalize-space(@class)," "), " category-description ")]//img')->item(0);
    if (!$imageNode || $imageNode->getAttribute('src') !== $plan['values'][$image] || !$imageNode->hasAttribute('alt') || $imageNode->getAttribute('alt') !== ''
        || $writer->create($directory,$delivery,$plan,(string)$actor->getId(),true,true) !== $categoryId) {
        throw new RuntimeException('Storefront category image URL, decorative alt or delivery replay differs from its layout.');
    }
    echo "Published a category with a mapped image URL and an explicitly empty alt attribute. Replay retained the category ID.\n";
} finally { $repository->delete($repository->get($categoryId,0)); }
