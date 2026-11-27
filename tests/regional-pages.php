<?php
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

$manager = $services->get(StoreManagerInterface::class);
$code = str_replace('-','_',$slug);
$regional = $services->get(\Magento\Store\Model\StoreFactory::class)->create()
    ->setCode($code)->setName('NOVA local translation test')->setWebsiteId($store->getWebsiteId())
    ->setGroupId($store->getStoreGroupId())->setIsActive(1);
$resource = $services->get(\Magento\Store\Model\ResourceModel\Store::class);
$resource->save($regional);
$config = $services->get(\Magento\Framework\App\Config\Storage\WriterInterface::class);
$regionalId = (int)$regional->getId();
$settings = [];
try {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $address = stream_socket_get_name($socket,false);
    fclose($socket);
    $settings = ['general/locale/code'=>'nl_NL','web/unsecure/base_url'=>'http://'.$address.'/','web/secure/base_url'=>'http://'.$address.'/'];
    foreach ($settings as $path=>$value) { $config->save($path,$value,'stores',$regionalId); }
    $manager->reinitStores();
    $region = $manager->getStore($regionalId);
    $family = ['url_group_id'=>'51','primary_url_id'=>$delivery['url_id'],'primary_language'=>'en-US',
        'primary_url'=>parse_url($delivery['url'],PHP_URL_PATH)];
    $primary = ['url_family'=>$family,'publication_status'=>'publish']+$delivery;
    $member = ['language'=>'nl-NL','url_id'=>'110','content_item_id'=>'111','content_item_version_id'=>'112',
        'url'=>rtrim($region->getBaseUrl('link',false),'/').'/'.$slug.'-nl']+$primary;
    $design = DraftWriter::captureExample($example);
    $plan = ['scope'=>[[(int)$store->getId()],(int)$example->getId()],'example'=>$design,
        'values'=>['title'=>'Original sample','content_heading'=>'Original sample'],'omit_on_create'=>[]];
    $localPlan = ['scope'=>[[$regionalId],(int)$example->getId()],'values'=>['title'=>'Vertaald advies','content_heading'=>'Vertaald advies']]+$plan;
    $write = fn ($item,$layout) => $writer->create($dir,$item,$layout,(string)$actor->getId(),true,true,true);
    try { $write($member,$localPlan); throw new LogicException('Translation was created before the original.'); }
    catch (\InSpace\Nova\WaitingForOriginal $expected) {}
    unset($primary['url_family']);
    $primaryId = $write($primary,$plan);
    $wrong = ['url_family'=>['primary_url_id'=>'991']+$family]+$member;
    try { $write($wrong,$localPlan); throw new LogicException('Claimed an original with a different service URL ID.'); }
    catch (\InSpace\Nova\WaitingForOriginal $expected) {}
    $memberId = $write($member,$localPlan);
    if ($write(['url_family'=>$family]+$primary,$plan) !== $primaryId) { throw new RuntimeException('Replaying the original lost its adopted family.'); }
    if ($primaryId === $memberId || $write($member,$localPlan) !== $memberId
        || $pages->getById($primaryId)->getTitle() !== 'Original sample'
        || array_map('intval',$pages->getById($memberId)->getStoreId()) !== [$regionalId]) {
        throw new RuntimeException('Regional identity, replay or store assignment failed.');
    }
    $memberFile = $dir.'/'.hash('sha256',json_encode([$regionalId,$slug.'-nl'],JSON_THROW_ON_ERROR));
    $relation = json_decode(file_get_contents($memberFile),true,flags:JSON_THROW_ON_ERROR);
    if ($relation['original_page_id'] !== $primaryId || $relation['url_group_id'] !== $family['url_group_id']) {
        throw new RuntimeException('The regional page lost the original native ID or service family.');
    }
    $foreign = ['domain_id'=>'999']+$member;
    try { $write($foreign,$localPlan); throw new LogicException('Accepted a foreign delivery for the regional page.'); }
    catch (RuntimeException $expected) { if (!str_contains($expected->getMessage(),'reservation')) { throw $expected; } }
    $other = ['url'=>$member['url'].'-other','url_id'=>'113']+$member;
    try { $write($other,$localPlan); throw new LogicException('Created two translations for one store.'); }
    catch (RuntimeException $expected) { if (!str_contains($expected->getMessage(),'already has a CMS page')) { throw $expected; } }
    $update = ['id'=>'00000000-0000-4000-8000-000000000022','version_number'=>2,'content_item_version_id'=>'114']+$member;
    $localPlan['values']['content_heading'] = 'Vertaald advies bijgewerkt';
    if ($write($update,$localPlan) !== $memberId) { throw new RuntimeException('Regional update changed the page ID.'); }
    // A separate local storefront process serves this store view at its own configured base URL.
    $router = $dir.'/storefront.php';
    file_put_contents($router,"<?php \$_SERVER['MAGE_RUN_CODE']=".var_export($code,true)."; \$_SERVER['MAGE_RUN_TYPE']='store'; \$_SERVER['SCRIPT_FILENAME']='/app/pub/index.php'; require '/app/pub/index.php';");
    $web = proc_open([PHP_BINARY,'-S',$address,'-t','/app/pub',$router],[1=>['file',$dir.'/web.log','a'],2=>['file',$dir.'/web.log','a']],$pipes,'/app');
    for ($i=0;$i<100;$i++) { if ($probe=@stream_socket_client('tcp://'.$address)) { fclose($probe); break; } usleep(20000); }
    $body = file_get_contents($member['url'],false,stream_context_create(['http'=>['follow_location'=>0,'timeout'=>30]]));
    if (!str_contains($body ?: '','Vertaald advies bijgewerkt') || !preg_match('/^HTTP\/\S+ 200\b/',$http_response_header[0] ?? '')) {
        throw new RuntimeException('The regional storefront did not serve the translated page.');
    }
    echo "Original and translation retained separate native pages, store assignments, duplicate handling and public regional content.\n";

    $examples = $services->get(\InSpace\Nova\CategoryExamples::class);
    $catalog = $services->get(\Magento\Catalog\Api\CategoryRepositoryInterface::class);
    $sample = $examples->search((int)$store->getId(),'demo-etalagegids')['categories'][0]['id'];
    $categoryPlan = static function ($view,$name) use ($examples,$sample) {
        $design = $examples->describe($view,$sample);
        return ['example'=>$design,'scope'=>['catalog_category',$view,$design['page_layout'],$design['display_mode'],$design['landing_block_id'],$sample],
            'values'=>['name'=>$name,'description'=>$name.' details','meta_title'=>$name.' SEO'],'omit_on_create'=>['meta_description']];
    };
    $en = ['url'=>$base.'/'.$slug.'.html','url_id'=>'200','content_item_id'=>'201']+$primary;
    $family = ['url_group_id'=>'61','primary_url_id'=>'200','primary_url'=>$en['url'],'primary_language'=>'en-US'];
    $nl = ['publication_status'=>'draft','url_family'=>$family,'url'=>rtrim($region->getBaseUrl('link',false),'/').'/'.$slug.'-nl.html','url_id'=>'210','content_item_id'=>'211']+$member;
    $enPlan = $categoryPlan((int)$store->getId(),'Original collection');
    $nlPlan = $categoryPlan($regionalId,'Nederlandse collectie');
    try { $write($nl,$nlPlan); throw new LogicException('Created the translated category without its original.'); }
    catch (\InSpace\Nova\WaitingForOriginal $expected) {}
    $categoryId = $write($en,$enPlan);
    $categoryResource = $services->get(\Magento\Catalog\Model\ResourceModel\Category::class);
    $readCategory = static fn ($field,$view) => $categoryResource->getAttributeRawValue($categoryId,$field,$view);
    foreach ([0,$regionalId] as $otherStore) {
        foreach (['name','description','meta_title'] as $field) {
            if ($readCategory($field,$otherStore) === $enPlan['values'][$field]) {
                throw new RuntimeException('Creating the original category exposed its '.$field.' in another store.');
            }
        }
    }
    $factory = $services->get(\Magento\Catalog\Model\CategoryFactory::class);
    $source = $catalog->get($categoryId,0);
    $child = $factory->create()->setStoreId(0)->setParentId($categoryId)->setPath($source->getPath().'/')
        ->setLevel($source->getLevel()+1)->setAttributeSetId($source->getAttributeSetId())
        ->setName('Child sample')->setUrlKey($slug.'-child')->setIsActive(false)->setIncludeInMenu(false);
    $categoryResource->save($child);
    try { $write($nl,$nlPlan); throw new LogicException('Changed a regional URL with descendant routes.'); }
    catch (RuntimeException $expected) { if (!str_contains($expected->getMessage(),'descendant storefront URLs')) { throw $expected; } }
    $services->get(\Magento\Framework\Registry::class)->register('isSecureArea',true,true);
    $catalog->delete($child);
    $edited = $services->get(\Magento\Catalog\Model\CategoryFactory::class)->create()->setStoreId($regionalId);
    $categoryResource->load($edited,$categoryId);
    $edited->setMetaTitle('Regionaal redactioneel advies');
    $categoryResource->saveAttribute($edited,'meta_title');
    try { $write($nl,$nlPlan); throw new LogicException('Replaced an existing regional SEO override.'); }
    catch (RuntimeException $expected) { if (!str_contains($expected->getMessage(),'editorial values')) { throw $expected; } }
    if ($readCategory('meta_title',$regionalId) !== 'Regionaal redactioneel advies') { throw new RuntimeException('Lost regional SEO.'); }
    $nlPlan['values']['meta_title'] = 'Regionaal redactioneel advies';
    if ($write($nl,$nlPlan) !== $categoryId || $write($nl,$nlPlan) !== $categoryId) {
        throw new RuntimeException('The category translation lost its shared category ID.');
    }
    if ($readCategory('is_active',$regionalId) || !$readCategory('is_active',(int)$store->getId())) {
        throw new RuntimeException('A translated draft changed public category visibility.');
    }
    $otherUrl = substr($nl['url'],0,-5).'-ander.html';
    try { $write(['url'=>$otherUrl,'url_id'=>'218']+$nl,$nlPlan); throw new LogicException('Reassigned an existing regional category.'); }
    catch (RuntimeException $expected) { if (!str_contains($expected->getMessage(),'already has a category delivery')) { throw $expected; } }
    $revision = ['publication_status'=>'publish','version_number'=>2,'content_item_version_id'=>'214','id'=>'00000000-0000-4000-8000-000000000214']+$nl;
    $nlPlan['values']['name'] = 'Nieuwe collectie';
    if ($write($revision,$nlPlan) !== $categoryId || $readCategory('name',$regionalId) !== 'Nieuwe collectie'
        || $readCategory('name',(int)$store->getId()) !== 'Original collection' || $readCategory('url_key',(int)$store->getId()) !== $slug
        || !$readCategory('is_active',(int)$store->getId()) || !$readCategory('is_active',$regionalId) || $readCategory('is_active',0)) {
        throw new RuntimeException('Localized category update changed the original, visibility or entity ID.');
    }
    foreach ([[$nl['url'],'Nieuwe collectie'],['http://127.0.0.1'.parse_url($en['url'],PHP_URL_PATH),'Original collection']] as [$url,$name]) {
        $host = $name === 'Original collection' ? "Host: 127.0.0.1:18753\r\n" : '';
        $body = file_get_contents($url,false,stream_context_create(['http'=>['header'=>$host,'follow_location'=>0,'timeout'=>30]]));
        if (!preg_match('/^HTTP\/\S+ 200\b/',$http_response_header[0] ?? '') || !str_contains($body ?: '',$name)) {
            throw new RuntimeException('The category storefront did not serve '.$name.'.');
        }
    }
    echo "Both category storefronts served their own names and URLs on one catalog entity after replay and update.\n";
} finally {
    if (isset($web) && is_resource($web)) { proc_terminate($web); proc_close($web); }
    foreach ([$memberId ?? null,$primaryId ?? null] as $id) {
        if ($id && str_starts_with($pages->getById($id)->getIdentifier(),$slug)) { $pages->deleteById($id); }
    }
    if (isset($categoryId) && $catalog->get($categoryId,0)->getUrlKey() === $slug) {
        $services->get(\Magento\Framework\Registry::class)->register('isSecureArea',true,true);
        $catalog->delete($catalog->get($categoryId,0));
    }
    foreach ($settings as $path=>$value) { $config->delete($path,'stores',$regionalId); }
    $services->get(\Magento\Framework\Registry::class)->register('isSecureArea',true,true);
    $resource->delete($regional);
    $manager->reinitStores();
}
