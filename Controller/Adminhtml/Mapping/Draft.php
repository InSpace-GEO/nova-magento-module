<?php

namespace InSpace\Nova\Controller\Adminhtml\Mapping;

use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Cms\Model\PageFactory;
use Magento\Framework\App\Action\HttpPostActionInterface;
use Magento\Framework\Exception\LocalizedException;
use Psr\Log\LoggerInterface;

class Draft extends Action implements HttpPostActionInterface
{
    public const ADMIN_RESOURCE = 'Magento_Cms::save';

    public function __construct(Context $context, private PageRepositoryInterface $pages, private PageFactory $factory, private LoggerInterface $logger)
    {
        parent::__construct($context);
    }

    public function execute()
    {
        $redirect = $this->resultRedirectFactory->create();
        try {
            $request = $this->getRequest();
            $source = $this->pages->getById((int) $request->getParam('page_id'));
            $field = $request->getParam('field');
            $value = $request->getParam('value');
            if (!$source->isActive() || !in_array($field, ['title', 'content_heading', 'meta_title', 'meta_description'], true)
                || !is_string($value) || trim($value) === '' || mb_strlen($value) > 255) {
                throw new LocalizedException(__('Choose an active CMS page and a supported text field.'));
            }
            $draft = $this->factory->create();
            if ($source->getCustomLayoutUpdateXml() || $source->getLayoutUpdateXml() || $source->getCustomLayoutUpdateSelected()) {
                throw new LocalizedException(__('This page has a page-specific layout update. It cannot be copied faithfully to a new URL key.'));
            }
            foreach (['title', 'content', 'content_heading', 'meta_title', 'meta_description', 'meta_keywords', 'page_layout', 'layout_update_xml', 'custom_theme', 'custom_layout_update_xml', 'custom_root_template', 'custom_theme_from', 'custom_theme_to'] as $attribute) {
                $draft->setData($attribute, $source->getData($attribute));
            }
            $draft->setStores($source->getStoreId());
            $draft->setIdentifier('nova-review-' . bin2hex(random_bytes(12)));
            $draft->setIsActive(false);
            $draft->setData($field, $value);
            $this->pages->save($draft);
            $this->messageManager->addSuccessMessage(__('Saved a disabled review copy. The source page is unchanged.'));
            return $redirect->setPath('cms/page/edit', ['page_id' => $draft->getId()]);
        } catch (LocalizedException $error) {
            $this->logger->warning('NOVA review copy failed', ['exception' => $error]);
            $this->messageManager->addErrorMessage($error->getMessage());
            return $redirect->setPath('nova/mapping/index');
        }
    }
}
