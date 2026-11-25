<?php

use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Cms\Model\PageFactory;
use Magento\Cms\Model\ResourceModel\Page\CollectionFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;

require '/app/app/bootstrap.php';
$om = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$om->get(State::class)->setAreaCode('adminhtml');
$existing = $om->get(CollectionFactory::class)->create()->addFieldToFilter('identifier', 'nova-service-example');
if (!$existing->getSize()) {
    $page = $om->get(PageFactory::class)->create();
    $page->setTitle('Service example');
    $page->setIdentifier('nova-service-example');
    $page->setContentHeading('Service example');
    $page->setContent('<p>Example service description.</p><aside>Contact the editorial team for availability.</aside>');
    $page->setIsActive(true);
    $page->setStores([0]);
    $om->get(PageRepositoryInterface::class)->save($page);
}
