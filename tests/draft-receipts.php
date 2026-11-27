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
if (rtrim($store->getBaseUrl('web',false),'/') !== 'http://127.0.0.1:18753') { throw new RuntimeException('This test requires the local Magento fixture.'); }
$pages = $services->get(PageRepositoryInterface::class);
$example = $services->get(PageFactory::class)->create()->getCollection()->addFieldToFilter('identifier','demo-boswand')->getFirstItem();
$example = $pages->getById($example->getId());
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
mkdir($dir,0700);
$socket = stream_socket_server('tcp://127.0.0.1:0');
$address = stream_socket_get_name($socket,false);
fclose($socket);
$origin = 'http://'.$address;
$service = proc_open([PHP_BINARY,'-S',$address,__DIR__.'/receipt-service.php'],[1=>['file',$dir.'/http.log','a'],2=>['file',$dir.'/http.log','a']],$pipes,null,['NOVA_TEST_RECEIPTS'=>$dir.'/history']);
try {
    for ($i=0;$i<100;$i++) {
        if ($probe=@stream_socket_client('tcp://'.$address)) { fclose($probe); break; }
        usleep(20000);
    }
    $site = $delivery['site_id'];
    $key = random_bytes(32);
    \InSpace\Nova\Connection::handle($dir,$key,['operation'=>'save','base_url'=>$origin,'site_id'=>$site,'token'=>'local-receipt-test']);
    $template = '00000000-0000-4000-8000-000000000003';
    $attempt = '00000000-0000-4000-8000-000000000004';
    $field = ['id'=>'heading','label'=>'Heading','required'=>true,'value_type'=>'text','constraints'=>[]];
    $delivery['configuration'] = ['id'=>$template,'revision'=>1,'page_type'=>'service','name'=>'Region','groups'=>[],'fields'=>[$field]];
    $delivery['content'] = ['heading'=>'Lokale inspectie'];
    $authority = ['scope'=>$plan['scope'],'template'=>['page_type'=>'service','name'=>'Region','definition'=>['fields'=>[$field]]],
        'targets'=>['heading'=>$keys[0]],'omissions'=>[$keys[2]]];
    $authority['example'] = DraftWriter::captureExample($example);
    $authority['example']['content'] .= '<p>Measure <strong class="measure">both walls</strong> first.</p>';
    $inline = array_search('both walls',array_map(fn ($item)=>$item['text'],ContentFields::discover($authority['example']['content'])),true);
    if ($inline === false) { throw new RuntimeException('Missing formatted destination.'); }
    $emphasis = ['id'=>'measure','label'=>'Measure','required'=>false]+$field;
    $authority['template']['definition']['fields'][] = $delivery['configuration']['fields'][] = $emphasis;
    $authority['targets']['measure'] = $inline;
    $delivery['content']['measure'] = 'hoogte & breedte';
    $runs = array_map(fn ($item)=>$item['text'],array_filter(ContentFields::discover($authority['example']['content']),fn ($item)=>!empty($item['run'])));
    foreach (['lead'=>'Measure','tail'=>'first.'] as $name=>$sample) {
        $target = array_search($sample,$runs,true);
        if ($target === false) { throw new RuntimeException('Missing mixed paragraph text.'); }
        $part = ['id'=>$name,'label'=>$sample,'required'=>false]+$field;
        $authority['template']['definition']['fields'][] = $delivery['configuration']['fields'][] = $part;
        $authority['targets'][$name] = $target;
    }
    $delivery['content'] += ['lead'=>'Meet','tail'=>'vóór montage.'];
    $folder = $dir.'/templates/'.hash('sha256',json_encode([$origin,$site],JSON_THROW_ON_ERROR));
    mkdir($folder,0700,true);
    // Revisions synchronized before the module advertised length limits must also be safe to write.
    $heading = ['id'=>'cms_heading','label'=>'CMS heading','required'=>false]+$field;
    $authority['template']['definition']['fields'][] = $delivery['configuration']['fields'][] = $heading;
    $authority['targets']['cms_heading'] = 'content_heading';
    $delivery['content']['cms_heading'] = str_repeat('é',255);
    file_put_contents($folder.'/'.$template.'-1.json',json_encode($authority,JSON_THROW_ON_ERROR));
    $oversized = $delivery;
    $oversized['content']['cms_heading'] .= 'x';
    $bad = json_encode($oversized,JSON_THROW_ON_ERROR);
    try {
        \InSpace\Nova\Connection::deliverDraft($dir,$key,$origin,$site,$bad,(string)$actor->getId(),$attempt,'"'.hash('sha256',$bad).'"',$writer);
        throw new LogicException('An oversized CMS heading was accepted.');
    } catch (RuntimeException $e) {
        if (!str_contains($e->getMessage(),'255-character limit')) { throw $e; }
    }
    if (file_exists($dir.'/history')) { throw new RuntimeException('An oversized CMS heading reached the receipt service.'); }
    $bytes = json_encode($delivery,JSON_THROW_ON_ERROR);
    $deliver = fn () => \InSpace\Nova\Connection::deliverDraft($dir,$key,$origin,$site,$bytes,(string)$actor->getId(),$attempt,'"'.hash('sha256',$bytes).'"',$writer);
    $listing = ['id'=>$delivery['id'],'content_item_version_id'=>$delivery['content_item_version_id'],
        'source_sha256'=>$delivery['source_sha256'],'created_at'=>'2026-01-01T00:00:00Z'];
    $second = ['id'=>'00000000-0000-4000-8000-000000000099']+$listing;
    $now = 1000;
    $calls = 0;
    $discover = static function ($cursor) use ($listing,$second,&$calls) {
        if (($calls++ === 0 ? null : '2') !== $cursor) { throw new LogicException('Lost the discovery checkpoint.'); }
        return json_encode(['items'=>$cursor === null ? [$listing,$second] : [],'next_cursor'=>'2'],JSON_THROW_ON_ERROR);
    };
    $run = function () use ($dir,$origin,$site,$discover,$deliver,$listing,&$now) {
        $queue = \InSpace\Nova\DeliveryWorker::run($dir,$origin,$site,$discover,static function ($item) use ($deliver,$listing) {
            if ($item !== $listing) { return 'independent item'; }
            return $deliver();
        },$now);
        $now += 3600;
        if (isset($queue['errors'][$listing['id']])) {
            if ($now === 4600 && $queue['items'] !== ['independent item']) { throw new LogicException('Blocked another queued delivery.'); }
            throw new RuntimeException($queue['errors'][$listing['id']]);
        }
        if ($queue['pending'] || count($queue['items']) !== 1) { throw new LogicException('Unexpected queue state.'); }
        return $queue['items'][0];
    };
    try { $run(); throw new LogicException('Accepted an acknowledgment for another event.'); }
    catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'identity mismatch')) { throw $e; } }
    foreach (['received_complete','publication_succeeded'] as $stage) {
        try { $run(); throw new LogicException('Missing receipt failure.'); }
        catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'HTTP 503')) { throw $e; } }
        $draft = $services->get(PageFactory::class)->create()->getCollection()->addFieldToFilter('identifier',$slug)->getFirstItem();
        if (($stage === 'received_complete') === (bool)$draft->getId()) { throw new RuntimeException('Native write occurred in the wrong phase.'); }
    }
    $id = $run();
    if ($id !== $deliver() || !$draft || $draft->getContentHeading() !== $delivery['content']['cms_heading'] || $draft->isActive() || (string)$draft->getId() !== $id || !str_contains($draft->getContent(),'<h2>Lokale inspectie</h2>')) {
        throw new RuntimeException('Receipt recovery produced a different native draft.');
    }
    $history = json_decode(file_get_contents($dir.'/history'),true,flags:JSON_THROW_ON_ERROR);
    if (array_column($history,'kind') !== ['received_complete','received_complete','received_complete','publication_succeeded','publication_succeeded']
        || $history[0] !== $history[1] || $history[1] !== $history[2] || $history[3] !== $history[4] || $history[0]['event_id'] === $history[3]['event_id']
        || $history[3]['publication']['native']['id'] !== $id || $history[3]['publication']['url_status'] !== 'provisional') {
        throw new RuntimeException('Incorrect receipt identity, order or native evidence.');
    }
    $journal = $dir.'/drafts/'.hash('sha256',json_encode([(int)$store->getId(),$slug],JSON_THROW_ON_ERROR));
    $retained = json_decode(file_get_contents($journal),true,flags:JSON_THROW_ON_ERROR);
    $foreign = $retained;
    $foreign['owner'][0] = 'https://different-service.test';
    if (\InSpace\Nova\DraftDelivery::confirmedPageUrl($dir,$retained) !== $delivery['url']
        || \InSpace\Nova\DraftDelivery::confirmedPageUrl($dir,$foreign) !== null
        || \InSpace\Nova\DraftDelivery::confirmedPageUrl($dir,['page_id'=>'0']+$retained) !== null) {
        throw new RuntimeException('Legacy migration lost the receipt URL or accepted a different service or page.');
    }
    echo "Receipt retries replayed both events around one verified native draft.\n";
    $publish = ['id'=>'00000000-0000-4000-8000-000000000088','language'=>'en','url'=>$base.'/wandadvies/'.$slug.'-public','publication_status'=>'publish']+$delivery;
    $publicBytes = json_encode($publish,JSON_THROW_ON_ERROR);
    $publicRun = fn (&$receipt = null) => \InSpace\Nova\Connection::deliverDraft($dir,$key,$origin,$site,$publicBytes,(string)$actor->getId(),$attempt,'"'.hash('sha256',$publicBytes).'"',$writer,true,$receipt);
    $settings = ['operation'=>'save','base_url'=>$origin,'site_id'=>$site,'posting_user_id'=>(string)$actor->getId()];
    \InSpace\Nova\Connection::handle($dir,$key,$settings);
    try { $publicRun(); throw new LogicException('Draft-only connection accepted active page creation.'); }
    catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'limited to draft')) { throw $e; } }
    \InSpace\Nova\Connection::handle($dir,$key,$settings+['publication_mode'=>'delivery']);
    file_put_contents($dir.'/history.snapshot',$publicBytes);
    $publicId = $publicRun($confirmed);
    if ($confirmed['cms_status'] !== 'enabled' || (string)$confirmed['native']['id'] !== (string)$publicId
        || $publicRun($replayed) !== $publicId || $replayed !== $confirmed) {
        throw new RuntimeException('The worker result did not retain the acknowledged native publication on replay.');
    }
    $publicPage = $pages->getById($publicId);
    if ($writer->pageRoute($publicPage)['path_prefix'] !== (parse_url($base,PHP_URL_PATH) ?? '').'/wandadvies/' || $writer->pageRoute($example) !== null) {
        throw new RuntimeException('The published nested route or the root-level example was misidentified.');
    }
    $guest = file_get_contents('http://127.0.0.1'.parse_url($publish['url'],PHP_URL_PATH),false,
        stream_context_create(['http'=>['header'=>"Host: 127.0.0.1:18753\r\n",'follow_location'=>0]]));
    $history = json_decode(file_get_contents($dir.'/history'),true,flags:JSON_THROW_ON_ERROR);
    $publication = end($history)['publication'];
    if (!$publicPage->isActive() || !str_contains($guest,'<h2>Lokale inspectie</h2>') || $publicRun() !== $publicId
        || !str_contains($guest,'Meet <strong class="measure">hoogte &amp; breedte</strong> vóór montage.')
        || $publication['cms_status'] !== 'enabled' || $publication['url_status'] !== 'final' || $publication['url'] !== $publish['url']) {
        throw new RuntimeException('Public storefront, page identity or publication receipt mismatch.');
    }
    try { $writer->create($dir,['url'=>$base.'/customer/account/login']+$publish,$plan,(string)$actor->getId(),true,true); throw new LogicException('Storefront route collision accepted.'); }
    catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'storefront route')) { throw $e; } }
    echo "Published page, anonymous storefront, final receipt, replay and reserved route checks passed.\n";
    $publicPage->setContent($publicPage->getContent().'<aside>Editor note</aside>')->setMetaTitle('Editor SEO');
    $pages->save($publicPage);
    $version = ['id'=>'00000000-0000-4000-8000-000000000089','version_number'=>2,'content_item_version_id'=>'102',
        'source_sha256'=>str_repeat('c',64),'publication_status'=>'draft','content'=>['heading'=>'Tweede inspectie','measure'=>'de vrije breedte','tail'=>'na montage.']]+$publish;
    $apply = static function (array $version) use ($dir,$key,$origin,$site,$actor,$attempt,$writer) {
        $bytes = json_encode($version,JSON_THROW_ON_ERROR);
        return \InSpace\Nova\Connection::deliverDraft($dir,$key,$origin,$site,$bytes,(string)$actor->getId(),$attempt,'"'.hash('sha256',$bytes).'"',$writer,true);
    };
    try { $apply($version); throw new LogicException('Existing publication permission allowed a live update.'); }
    catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'live page updates')) { throw $e; } }
    \InSpace\Nova\Connection::handle($dir,$key,$settings+['publication_mode'=>'delivery_updates']);
    if ($apply($version) !== $publicId || $apply($version) !== $publicId) { throw new RuntimeException('Update changed native ID.'); }
    $current = $pages->getById($publicId);
    $guest = file_get_contents('http://127.0.0.1'.parse_url($publish['url'],PHP_URL_PATH),false,
        stream_context_create(['http'=>['header'=>"Host: 127.0.0.1:18753\r\n",'follow_location'=>0]]));
    $events = json_decode(file_get_contents($dir.'/history'),true,flags:JSON_THROW_ON_ERROR);
    if (end($events)['publication']['cms_status'] !== 'enabled' || !$current->isActive()
        || array_map('intval',(array)$current->getStoreId()) !== [(int)$store->getId()] || $current->getMetaTitle() !== 'Editor SEO'
        || !str_contains($guest,'<h2>Tweede inspectie</h2>') || !str_contains($guest,'<aside>Editor note</aside>')) {
        throw new RuntimeException('Updated CMS page failed storefront, receipt, store or editor preservation checks.');
    }
    if (!str_contains($guest,'Meet <strong class="measure">de vrije breedte</strong> na montage.')) {
        throw new RuntimeException('The formatted storefront text did not update in place.');
    }
    foreach ([['version_number'=>1],['version_number'=>3,'url_id'=>'999']] as $invalid) {
        try {
            $apply($invalid+['id'=>'00000000-0000-4000-8000-0000000000'.(isset($invalid['url_id'])?'91':'90'),
                'content_item_version_id'=>'103']+$version);
            throw new LogicException('Accepted stale or foreign update.');
        } catch (RuntimeException $e) {
            if (!str_contains($e->getMessage(),'reservation') && !str_contains($e->getMessage(),'available update target')) { throw $e; }
        }
    }
    echo "A newer version updated the same enabled page and preserved its store, editor markup and metadata. Stale and foreign versions were rejected.\n";
    $collision = ['id'=>'00000000-0000-4000-8000-0000000000cf','url'=>$base.'/'.$example->getIdentifier()]+$publish;
    $historyFile = $dir.'/history';
    $offset = count(json_decode(file_get_contents($historyFile),true,flags:JSON_THROW_ON_ERROR));
    touch($historyFile.'.lose-failure-ack');
    try { $apply($collision); throw new LogicException('Accepted lost failure acknowledgment.'); }
    catch (\InSpace\Nova\ServiceReadError $e) {
        if ($e->getCode() !== 503 || $e->retryAt(1000) !== 1900) { throw $e; }
    }
    for ($pass=0;$pass<2;$pass++) {
        try { $apply($collision); throw new LogicException('Returned a native ID for an occupied URL.'); }
        catch (\InSpace\Nova\ReportedPublicationFailure $e) {}
    }
    $events = array_slice(json_decode(file_get_contents($historyFile),true,flags:JSON_THROW_ON_ERROR),$offset);
    if (array_column($events,'kind') !== ['received_complete','publication_failed','publication_failed']
        || $events[1] !== $events[2] || $events[1]['reason'] !== 'destination_url_occupied' || isset($events[1]['publication'])) {
        throw new RuntimeException('The collision did not retain its failure receipt across retries.');
    }
    echo "An occupied destination reported one stable failure event and replayed its acknowledgment.\n";
    $withdrawn = ['id'=>'00000000-0000-4000-8000-0000000000df']+$collision;
    touch($historyFile.'.withdraw');
    for ($pass=0;$pass<2;$pass++) {
        try { $apply($withdrawn); throw new LogicException('Accepted withdrawn delivery.'); }
        catch (\InSpace\Nova\ServiceReadError $e) { if ($e->getCode() !== 410) { throw $e; } }
    }
    $path = $dir.'/attempts/'.hash('sha256',json_encode([$origin,$site,$withdrawn['id'],$attempt],JSON_THROW_ON_ERROR));
    $journal = json_decode(file_get_contents($path),true,flags:JSON_THROW_ON_ERROR);
    $history = json_decode(file_get_contents($historyFile),true,flags:JSON_THROW_ON_ERROR);
    $events = array_values(array_filter($history,fn ($event)=>$event['delivery_id'] === $withdrawn['id']));
    if (array_column($events,'kind') !== ['received_complete','publication_failed'] || $journal['phase'] !== 'retired'
        || $journal['event'] !== $events[1] || json_decode($journal['bytes'],true) !== $withdrawn) {
        throw new RuntimeException('A withdrawn attempt lost its evidence or resent a receipt.');
    }
    echo "A withdrawn attempt retained its snapshot and pending receipt without resending.\n";
    $conflict = ['id'=>'00000000-0000-4000-8000-0000000000cc','url'=>$delivery['url'].'-conflict']+$delivery;
    touch($historyFile.'.conflict');
    try { $apply($conflict); throw new LogicException('Accepted a conflicting receipt.'); }
    catch (\InSpace\Nova\ServiceReadError $e) { if ($e->getCode() !== 409) { throw $e; } }
    touch($historyFile.'.denied');
    try { $apply($conflict); throw new LogicException('Accepted a denied receipt.'); }
    catch (\InSpace\Nova\ServiceReadError $e) { if ($e->getCode() !== 403) { throw $e; } }
    $confirmedId = $apply($conflict);
    $history = json_decode(file_get_contents($historyFile),true,flags:JSON_THROW_ON_ERROR);
    $events = array_values(array_filter($history,fn ($event)=>$event['delivery_id'] === $conflict['id']));
    if (array_column($events,'kind') !== ['received_complete','publication_succeeded','publication_succeeded','publication_succeeded']
        || $events[1] !== $events[2] || $events[2] !== $events[3] || (string)$confirmedId !== $events[1]['publication']['native']['id']) {
        throw new RuntimeException('Resolving the receipt conflict changed the saved native identity or receipt.');
    }
    echo "A conflict after the native save retained the same page and receipt on resume.\n";
    $private = $dir.'/var/nova-private';
    $webSecret = bin2hex(random_bytes(32));
    \InSpace\Nova\Connection::handle($private,(string)$services->get(\Magento\Framework\App\DeploymentConfig::class)->get('crypt/key'),$settings+[
        'token'=>'local-receipt-test','webhook_secret'=>$webSecret]);
    $webFolder = $private.'/templates/'.basename($folder);
    mkdir($webFolder,0700,true);
    copy($folder.'/'.$template.'-1.json',$webFolder.'/'.$template.'-1.json');
    $webDelivery = ['id'=>'00000000-0000-4000-8000-0000000000ed','url'=>$delivery['url'].'-http']+$delivery;
    $webDelivery['url_family'] = ['url_group_id'=>'73','primary_url_id'=>$webDelivery['url_id'],'primary_language'=>'en-US',
        'primary_url'=>parse_url($webDelivery['url'],PHP_URL_PATH)];
    file_put_contents($dir.'/history.snapshot',json_encode($webDelivery,JSON_THROW_ON_ERROR));
    $offset = count(json_decode(file_get_contents($historyFile),true,flags:JSON_THROW_ON_ERROR));
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket,false);
    fclose($socket);
    // Magento accepts directory overrides through bootstrap parameters. Both PHP processes need the same private store.
    file_put_contents($dir.'/isolate.php', "<?php \$_SERVER['MAGE_DIRS']['var']['path'] = __DIR__.'/var';");
    file_put_contents($dir.'/fixture.ini','auto_prepend_file="'.$dir.'/isolate.php"');
    $scan = (getenv('PHP_INI_SCAN_DIR') ?: '').PATH_SEPARATOR.$dir;
    $web = proc_open([PHP_BINARY,'-S',$address,'-t','/app/pub'],
        [1=>['file',$dir.'/web.log','a'],2=>['file',$dir.'/web.log','a']],$pipes,'/app',['PHP_INI_SCAN_DIR'=>$scan]+getenv());
    try {
        for ($i=0;$i<100;$i++) {
            if ($probe=@stream_socket_client('tcp://'.$address)) { fclose($probe); break; }
            usleep(20000);
        }
        $body = json_encode(['event'=>'content.ready','content_id'=>'13','site'=>$site,'version'=>1],JSON_THROW_ON_ERROR);
        $timestamp = time();
        $signature = hash_hmac('sha256',$timestamp.'.'.$body,$webSecret);
        $request = curl_init('http://'.$address.'/index.php/novaposting/posting/ready');
        curl_setopt_array($request,[CURLOPT_POSTFIELDS=>$body,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>30,
            CURLOPT_HTTPHEADER=>['Content-Type: application/json','Host: 127.0.0.1:18753','X-Nova-Timestamp: '.$timestamp,'X-Nova-Signature: sha256='.$signature]]);
        $response = curl_exec($request);
        if (curl_getinfo($request,CURLINFO_RESPONSE_CODE) !== 202 || empty(json_decode((string)$response,true)['wake_accepted'])) {
            throw new RuntimeException('Magento did not acknowledge the signed HTTP notification (HTTP '.curl_getinfo($request,CURLINFO_RESPONSE_CODE).').');
        }
        $wake = \InSpace\Nova\ReadyWake::path($private,$origin,$site);
        for ($i=0;$i<200 && \InSpace\Nova\ReadyWake::pending($wake);$i++) { usleep(100000); }
        $events = array_slice(json_decode(file_get_contents($historyFile),true,flags:JSON_THROW_ON_ERROR),$offset);
        if (array_column($events,'kind') !== ['received_complete','publication_succeeded']
            || array_unique(array_column($events,'delivery_id')) !== [$webDelivery['id']]
            || \InSpace\Nova\ReadyWake::pending($wake)) {
            throw new RuntimeException('The signed HTTP notification did not finish the draft and receipt.');
        }
        $webPage = $pages->getById($events[1]['publication']['native']['id']);
        if ($webPage->isActive() || $webPage->getIdentifier() !== $slug.'-http'
            || !str_contains($webPage->getContent(),'Lokale inspectie')) {
            throw new RuntimeException('The receipt did not identify the mapped Magento review page.');
        }
        $state = \InSpace\Nova\Connection::handle($private,(string)$services->get(\Magento\Framework\App\DeploymentConfig::class)->get('crypt/key'),[]);
        $blocked = array_column($state['failed_deliveries'],null,'id')['00000000-0000-4000-8000-0000000000dc'] ?? [];
        if (($blocked['block_reason'] ?? null) !== 'remote_identity_conflict' || !$blocked['blocked'] || $blocked['failures'] !== 1) {
            throw new RuntimeException('HTTP 412 did not block the conflicting delivery on its first fetch.');
        }
        $goneId = '00000000-0000-4000-8000-0000000000de';
        $goneLogs = array_values(array_filter($state['log'],fn ($row)=>$row['id'] === $goneId));
        if (count($goneLogs) !== 1 || $goneLogs[0]['message'] !== 'Delivery superseded by posting-service (HTTP 410)'
            || in_array($goneId,array_column($state['failed_deliveries'],'id'),true)) {
            throw new RuntimeException('The withdrawn delivery was not retired and logged.');
        }
        echo "Magento acknowledged a signed HTTP notification and fetched, wrote and reported the disabled CMS page.\n";
    } finally {
        proc_terminate($web);
        proc_close($web);
    }
} finally {
    $conflictPage = $services->get(PageFactory::class)->create()->getCollection()->addFieldToFilter('identifier',$slug.'-conflict')->getFirstItem();
    if ($conflictPage->getId() && !$conflictPage->isActive() && $conflictPage->getIdentifier() === $slug.'-conflict') { $pages->deleteById($conflictPage->getId()); }
    $webPage = $services->get(PageFactory::class)->create()->getCollection()->addFieldToFilter('identifier',$slug.'-http')->getFirstItem();
    if ($webPage->getId() && !$webPage->isActive() && $webPage->getIdentifier() === $slug.'-http') { $pages->deleteById($webPage->getId()); }
    $publicPage = $services->get(PageFactory::class)->create()->getCollection()->addFieldToFilter('identifier',$slug.'-public')->getFirstItem();
    if ($publicPage->getId() && $publicPage->getIdentifier() === $slug.'-public') { $pages->deleteById($publicPage->getId()); }
    proc_terminate($service);
    proc_close($service);
    $draft = $services->get(PageFactory::class)->create()->getCollection()->addFieldToFilter('identifier',$slug)->getFirstItem();
    if ($draft->getId() && !$draft->isActive() && $draft->getIdentifier() === $slug) { $pages->deleteById($draft->getId()); }
    $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) { $file->isDir() ? rmdir($file->getPathname()) : unlink($file->getPathname()); }
    rmdir($dir);
}
