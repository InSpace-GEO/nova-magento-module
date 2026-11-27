<?php
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Cms\Model\PageFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Store\Model\StoreManagerInterface;

require '/app/app/bootstrap.php';
$_SERVER['SCRIPT_FILENAME'] = BP.'/pub/index.php';
$services = Bootstrap::create(BP,$_SERVER)->getObjectManager();
$services->get(State::class)->setAreaCode('adminhtml');
$manager = $services->get(StoreManagerInterface::class);
$default = $manager->getDefaultStoreView();
if (rtrim($default->getBaseUrl('web',false),'/') !== 'http://127.0.0.1:18753') { throw new RuntimeException('Local Magento preview required.'); }
$code = 'nova_nl';
try { $regional = $manager->getStore($code); }
catch (\Magento\Framework\Exception\NoSuchEntityException $error) {
    $regional = $services->get(\Magento\Store\Model\StoreFactory::class)->create()->setCode($code)->setName('NOVA Nederlands')
        ->setWebsiteId($default->getWebsiteId())->setGroupId($default->getStoreGroupId())->setIsActive(1);
    $services->get(\Magento\Store\Model\ResourceModel\Store::class)->save($regional);
}
if ($regional->getName() !== 'NOVA Nederlands') { throw new RuntimeException('Another store uses the fixture code.'); }
$config = $services->get(\Magento\Framework\App\Config\Storage\WriterInterface::class);
// Magento parses store codes globally but generates links using the store-view setting.
if (!$services->get(\Magento\Framework\App\Config\ScopeConfigInterface::class)->isSetFlag('web/url/use_store')) {
    foreach ($manager->getStores() as $view) {
        if ($view->getId() !== $regional->getId()) {
            $config->save('web/url/use_store',(int)$view->isUseStoreInUrl(),'stores',(int)$view->getId());
        }
    }
    $config->save('web/url/use_store','1','default',0);
}
$config->save('general/locale/code','nl_NL','stores',(int)$regional->getId());
$config->save('web/url/use_store','1','stores',(int)$regional->getId());
$manager->reinitStores();
$pages = $services->get(PageFactory::class);
$identifier = 'collectieadvies/materialen';
if (!$pages->create()->getCollection()->addFieldToFilter('identifier',$identifier)->getSize()) {
    $example = $pages->create()->setTitle('Materialen voor wandbekleding')->setContentHeading('Materialen voor wandbekleding')
        ->setIdentifier($identifier)->setIsActive(true)->setStores([0])->setContent('<h2>Een materiaal kiezen</h2><p>Vergelijk de afwerking van papier en vlies voor de studeerkamer.</p>');
    $services->get(PageRepositoryInterface::class)->save($example);
}
echo $manager->getStore($code)->getBaseUrl('link',false).$identifier.PHP_EOL;
