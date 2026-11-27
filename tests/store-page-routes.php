<?php
use InSpace\Nova\DraftWriter;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Cms\Model\PageFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Store\Model\StoreManagerInterface;

require '/app/app/bootstrap.php';
$_SERVER['SCRIPT_FILENAME'] = BP.'/pub/index.php';
$services = Bootstrap::create(BP,$_SERVER)->getObjectManager();
$services->get(State::class)->setAreaCode('adminhtml');
$stores = $services->get(StoreManagerInterface::class);
$default = $stores->getDefaultStoreView();
if (rtrim($default->getBaseUrl('web',false),'/') !== 'http://127.0.0.1:18753') { throw new RuntimeException('Local Magento preview required.'); }
$dutch = (int)$stores->getStore('nova_nl')->getId();
$id = $services->get(PageFactory::class)->create()->getCollection()->addFieldToFilter('identifier','collectieadvies/materialen')->getFirstItem()->getId();
$page = $services->get(PageRepositoryInterface::class)->getById($id);
$writer = $services->get(DraftWriter::class);
if ($writer->pageStores($page,'') !== [0] || $writer->pageRoute($page) !== null) { throw new RuntimeException('Shared layout scope changed.'); }
foreach ([$dutch.'/x',-1,0] as $invalid) {
    try { $writer->pageStores($page,$invalid); throw new LogicException('Accepted an invalid store selection.'); }
    catch (InvalidArgumentException $expected) {}
}
$defaultId = (int)$default->getId();
foreach ([$defaultId=>'/index.php/',$dutch=>'/index.php/nova_nl/'] as $storeId=>$base) {
    if ($writer->pageStores($page,(string)$storeId) !== [$storeId]
        || $writer->pageRoute($page,$storeId) !== ['path_prefix'=>$base.'collectieadvies/','installation_path'=>$base]) {
        throw new RuntimeException('Incorrect scoped store or template route.');
    }
}
$unassigned = clone $page;
$unassigned->setStoreId([$defaultId]);
try { $writer->pageStores($unassigned,$dutch); throw new LogicException('Accepted a store outside the example assignment.'); }
catch (InvalidArgumentException $expected) {}
$stale = clone $page;
$stale->setIdentifier('nova-service-example');
try { $writer->pageStores($stale,$dutch); throw new LogicException('Accepted a different page at the example identifier.'); }
catch (InvalidArgumentException $expected) {}
echo "Verified shared and scoped layout ownership, native page identity and localized template routes.\n";
