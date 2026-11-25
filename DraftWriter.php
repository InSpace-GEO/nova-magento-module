<?php
namespace InSpace\Nova;

use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Cms\Model\PageFactory;
use Magento\Framework\Acl\Builder as AclBuilder;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\UrlRewrite\Model\UrlFinderInterface;
use Magento\User\Model\UserFactory;
use RuntimeException;

final class DraftWriter
{
    /** Only the fields copied to new CMS pages belong to a synchronized design. */
    public static function captureExample(\Magento\Cms\Api\Data\PageInterface $page): array
    {
        $fields = [];
        foreach (['title','content_heading','content','meta_title','meta_keywords','meta_description','page_layout','layout_update_xml',
            'custom_theme','custom_root_template','custom_layout_update_xml','custom_theme_from','custom_theme_to','layout_update_selected'] as $field) {
            $fields[$field] = $page->getData($field);
        }
        return $fields;
    }

    public function __construct(
        private PageRepositoryInterface $pages,
        private PageFactory $factory,
        private StoreManagerInterface $stores,
        private ScopeConfigInterface $config,
        private UrlFinderInterface $rewrites,
        private UserFactory $users,
        private AclBuilder $acl,
        private \Magento\Framework\App\Route\ConfigInterface $routes
    ) {}

    public function create(string $directory, array $delivery, array $plan, string $actorId, bool $verify = false, bool $allowPublish = false): string
    {
        foreach (['client_id','domain_id','url_id','content_item_id','content_item_version_id'] as $key) {
            if (!DeliveryPage::decimalId($delivery[$key] ?? null)) { throw new RuntimeException('Missing delivery source identity.'); }
        }
        $intent = PublicationPolicy::resolve($delivery,'draft');
        $publish = $allowPublish && $intent === 'publish';
        if (!is_int($delivery['version_number'] ?? null) || $delivery['version_number'] < 1
            || isset($delivery['url_family']) || (!$publish && $intent !== 'draft')) {
            throw new RuntimeException('Delivery requires a different publication policy.');
        }
        $actor = $this->users->create()->load($actorId);
        if (!$actor->getId() || !$actor->getIsActive() || !$actor->getRole()->getId()
            || !$this->acl->getAcl()->isAllowed($actor->getRole()->getId(),'Magento_Cms::save')) {
            throw new RuntimeException('The posting user cannot save CMS pages.');
        }
        [$scope,$exampleId] = $plan['scope'];
        $stores = $scope;
        $design = $plan['example'] ?? null;
        if ($design === null) {
            // Revisions synchronized before example capture use the original live-page behavior.
            $example = $this->pages->getById($exampleId);
            $assigned = array_map('intval',(array)$example->getStoreId());
            sort($assigned);
            if (!$example->isActive() || $assigned !== $scope) { throw new RuntimeException('Example page or store assignment changed.'); }
            $design = self::captureExample($example);
        }
        $url = rtrim((string)($delivery['url'] ?? ''),'/');
        $language = strtolower(str_replace('_','-',(string)($delivery['language'] ?? '')));
        $matches = [];
        foreach ($this->stores->getStores() as $store) {
            $storeId = (int)$store->getId();
            if (!$store->isActive() || (!in_array(0,$stores,true) && !in_array($storeId,$stores,true))) { continue; }
            $locale = $this->config->getValue('general/locale/code',ScopeInterface::SCOPE_STORE,$storeId);
            if ($language !== strtolower(str_replace('_','-',(string)$locale))) { continue; }
            foreach ([false,true] as $secure) {
                $base = rtrim($store->getBaseUrl('link',$secure),'/').'/';
                if (str_starts_with($url,$base)) { $matches[$storeId] = substr($url,strlen($base)); }
            }
        }
        if (count($matches) !== 1) { throw new RuntimeException('Destination does not identify a unique store view and locale.'); }
        $storeId = array_key_first($matches);
        $identifier = $matches[$storeId];
        if ($publish && $this->routes->getRouteByFrontName(explode('/',$identifier,2)[0],'frontend')) {
            throw new RuntimeException('This URL belongs to a Magento storefront route.');
        }
        if (!preg_match('~^[a-z0-9_-]+(?:/[a-z0-9_-]+)*$~D',$identifier)) { throw new RuntimeException('Invalid CMS page identifier.'); }
        $page = $this->factory->create();
        foreach ($design as $field => $value) {
            $page->setData($field,$value);
        }
        $changes = [];
        foreach ($plan['values'] + array_fill_keys($plan['omit_on_create'],null) as $field => $value) {
            if (in_array($field,['title','content_heading','meta_title','meta_description'],true)) {
                if ($field === 'title' && trim((string)$value) === '') { throw new RuntimeException('A CMS page title is required.'); }
                if (str_contains((string)$value,'{{')) { throw new RuntimeException('Template directives are unsupported in mapped page attributes.'); }
                $page->setData($field,$value ?? '');
            } else { $changes[$field] = $value; }
        }
        $page->setContent(ContentFields::replace((string)$design['content'],$changes));
        $page->setIdentifier($identifier)->setStores([$storeId])->setStoreId([$storeId])->setIsActive($publish);
        $expected = [];
        if ($verify) {
            foreach (['title','content_heading','meta_title','meta_description','content'] as $key) {
                $expected[$key] = (string)$page->getData($key);
            }
        }
        if (!is_dir($directory) && !mkdir($directory,0700,true) && !is_dir($directory)) { throw new RuntimeException('Draft storage unavailable.'); }
        $file = $directory.'/'.hash('sha256',json_encode([$storeId,$identifier],JSON_THROW_ON_ERROR));
        $lock = fopen($file.'.lock','c');
        if (!$lock || !flock($lock,LOCK_EX)) { throw new RuntimeException('Cannot lock page destination.'); }
        try {
            $identity = [$delivery['site_id'],$delivery['url_id'],$delivery['id'],$delivery['content_item_version_id'],$delivery['source_sha256']];
            if (is_file($file)) {
                $record = json_decode(file_get_contents($file),true,flags:JSON_THROW_ON_ERROR);
                if ($record['identity'] !== $identity || empty($record['page_id'])) { throw new RuntimeException('A previous reservation for this URL requires review.'); }
                $saved = $this->pages->getById($record['page_id']);
            } else {
                if ($page->getCollection()->addStoreFilter($storeId)->addFieldToFilter('identifier',$identifier)->getSize()
                    || $this->rewrites->findOneByData(['store_id'=>$storeId,'request_path'=>$identifier])) {
                    throw new RuntimeException('The destination URL is already in use.');
                }
                $this->record($file,['identity'=>$identity]);
                $saved = $this->pages->save($page);
                $this->record($file,['identity'=>$identity,'page_id'=>$saved->getId()]);
                $saved = $this->pages->getById($saved->getId());
            }
            if ((bool)$saved->isActive() !== $publish || $saved->getIdentifier() !== $identifier || array_map('intval',(array)$saved->getStoreId()) !== [$storeId]) {
                throw new RuntimeException('The stored page status, identifier or store assignment changed.');
            }
            if ($publish && (string)$page->checkIdentifier($identifier,$storeId) !== (string)$saved->getId()) {
                throw new RuntimeException('The storefront cannot resolve the published CMS page.');
            }
            foreach ($expected as $key=>$value) {
                if ((string)$saved->getData($key) !== $value) {
                    throw new RuntimeException('Cannot verify the stored review page against its planned content.');
                }
            }
            return (string)$saved->getId();
        } finally { flock($lock,LOCK_UN); fclose($lock); }
    }

    private function record(string $file, array $record): void
    {
        $tmp = tempnam(dirname($file),'draft-');
        try {
            $json = json_encode($record,JSON_THROW_ON_ERROR);
            if (!$tmp || file_put_contents($tmp,$json) !== strlen($json) || !rename($tmp,$file)) { throw new RuntimeException('Cannot persist review page identity.'); }
        } finally { if ($tmp && is_file($tmp)) { unlink($tmp); } }
    }
}
