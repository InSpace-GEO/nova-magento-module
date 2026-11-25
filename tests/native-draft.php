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
try {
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
    $headers = get_headers('http://127.0.0.1'.parse_url($delivery['url'],PHP_URL_PATH),false,stream_context_create(['http'=>['header'=>"Host: 127.0.0.1:18753\r\n",'follow_location'=>0]]));
    if (!preg_match('/^HTTP\/\S+ 404\b/',$headers[0] ?? '')) { throw new RuntimeException('Anonymous storefront did not return 404.'); }
    try {
        $writer->create($dir,['url'=>$base.'/demo-boswand']+$delivery,$plan,(string)$actor->getId());
        throw new LogicException('Accepted an occupied URL.');
    } catch (RuntimeException $e) { if (!str_contains($e->getMessage(),'already in use')) { throw $e; } }
    $blank = $services->get(PageFactory::class)->create()->setIdentifier($slug.'-blank')->setStores([(int)$store->getId()])
        ->setTitle('Fallback title test')->setContentHeading('')->setContent('<p>Blank heading fixture</p>')->setIsActive(true);
    $blank = $pages->save($blank);
    $html = file_get_contents('http://127.0.0.1'.parse_url($delivery['url'],PHP_URL_PATH).'-blank',false,
        stream_context_create(['http'=>['header'=>"Host: 127.0.0.1:18753\r\n",'follow_location'=>0]]));
    $document = new DOMDocument();
    $document->loadHTML($html,LIBXML_NOERROR | LIBXML_NOWARNING | LIBXML_NONET);
    if (!str_contains($document->textContent,'Blank heading fixture')) { throw new RuntimeException('Blank heading fixture did not render.'); }
    $titles = (new DOMXPath($document))->query('//main//*[contains(concat(" ",normalize-space(@class)," ")," page-title ")]');
    foreach ($titles as $title) {
        if (trim($title->textContent) !== '') { throw new RuntimeException('The fixture theme uses a visible fallback heading.'); }
    }
    echo "Luma rendered no visible content heading for the empty field\n";
    echo "Disabled page creation, heading and SEO mapping, omission, directive preservation, replay, collision and guest visibility passed\n";
} finally {
    if (isset($blank) && $blank->getId() && $blank->getIdentifier() === $slug.'-blank') { $pages->delete($blank); }
    if (isset($draft) && !$draft->isActive() && $draft->getIdentifier() === $slug) { $pages->delete($draft); }
    foreach (glob($dir.'/*') as $path) { unlink($path); }
    if (is_dir($dir)) { rmdir($dir); }
}
