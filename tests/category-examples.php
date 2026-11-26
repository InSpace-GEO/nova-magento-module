<?php
use InSpace\Nova\CategoryExamples;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Store\Model\StoreManagerInterface;

require '/app/app/bootstrap.php';
$services = Bootstrap::create(BP,$_SERVER)->getObjectManager();
$services->get(State::class)->setAreaCode('adminhtml');
$store = $services->get(StoreManagerInterface::class)->getDefaultStoreView();
if (parse_url($store->getBaseUrl(),PHP_URL_PORT) !== 18753) { throw new RuntimeException('Local preview store required.'); }
$examples = $services->get(CategoryExamples::class);
$id = (int)$store->getId();
foreach (['demo-bosmotieven'=>'Bosmotieven','demo-etalagegids'=>'Etalagegids'] as $key=>$name) {
    $items = $examples->search($id,$key);
    if ($items['more'] || count($items['categories']) !== 1 || $items['categories'][0]['name'] !== $name) {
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
try {
    $examples->describe($id,(int)$store->getRootCategoryId());
    throw new LogicException('The store root appeared as an editable category.');
} catch (InvalidArgumentException $expected) {}
echo "Store-scoped category lookup, native paths, SEO and shared block ownership passed.\n";
