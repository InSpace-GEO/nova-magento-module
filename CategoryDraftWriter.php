<?php
namespace InSpace\Nova;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Model\CategoryFactory;
use Magento\Catalog\Model\ResourceModel\Category as CategoryResource;
use Magento\CatalogUrlRewrite\Model\CategoryUrlPathGenerator;
use Magento\Cms\Model\PageFactory;
use Magento\Framework\App\Config\ScopeConfigInterface;
use Magento\Store\Model\ScopeInterface;
use Magento\Store\Model\StoreManagerInterface;
use Magento\UrlRewrite\Model\UrlFinderInterface;
use RuntimeException;

final class CategoryDraftWriter
{
    public function __construct(
        private CategoryRepositoryInterface $categories,
        private CategoryFactory $factory,
        private CategoryResource $resource,
        private CategoryUrlPathGenerator $paths,
        private ScopeConfigInterface $config,
        private StoreManagerInterface $stores,
        private UrlFinderInterface $rewrites,
        private PageFactory $pages
    ) {}

    public function create(string $directory, array $delivery, array $plan, int $store, string $identifier): string
    {
        $design = $plan['example'] ?? [];
        $parentId = $design['parent_id'] ?? 0;
        if (!is_int($parentId) || $parentId < 1 || ($design['store_id'] ?? null) !== $store) {
            throw new RuntimeException('The synchronized category example has no parent in this store view.');
        }
        $parent = $this->categories->get($parentId,$store);
        if (!in_array((string)$this->stores->getStore($store)->getRootCategoryId(),explode('/',$parent->getPath()),true)) {
            throw new RuntimeException('The category parent moved outside the destination store.');
        }
        $suffix = (string)$this->config->getValue('catalog/seo/category_url_suffix',ScopeInterface::SCOPE_STORE,$store);
        $leaf = basename($identifier);
        $key = $suffix === '' ? $leaf : substr($leaf,0,-strlen($suffix));
        if (($suffix !== '' && !str_ends_with($leaf,$suffix)) || !preg_match('/^[a-z0-9_-]+$/D',$key)) {
            throw new RuntimeException('The destination does not use a valid category URL key and store suffix.');
        }
        $category = $this->factory->create()->setStoreId(0)->setParentId($parentId)
            ->setPath($parent->getPath().'/')->setLevel($parent->getLevel()+1)->setUrlKey($key)
            ->setIsActive(false)->setIncludeInMenu(false)->setAttributeSetId($this->resource->getEntityType()->getDefaultAttributeSetId());
        $candidate = clone $category;
        $candidate->setStoreId($store);
        if ($this->paths->getUrlPathWithSuffix($candidate,$store) !== $identifier) {
            throw new RuntimeException('Choose a sibling URL beneath the synchronized category parent.');
        }
        $fields = ['name','description','meta_title','meta_description'];
        $values = $design['values'] ?? [];
        foreach ($plan['values'] + array_fill_keys($plan['omit_on_create'], '') as $handle=>$value) {
            if (!in_array($handle,$fields,true) || !is_string($value) || str_contains($value,'{{')) {
                throw new RuntimeException('Unsupported category field or template directive.');
            }
            $values[$handle] = $handle === 'description' ? htmlspecialchars($value,ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8') : $value;
        }
        if (trim($values['name'] ?? '') === '') { throw new RuntimeException('The category needs a name.'); }
        foreach ($fields as $handle) { $category->setData($handle,$values[$handle] ?? ''); }
        $category->setDisplayMode($design['display_mode'])->setPageLayout($design['page_layout'])
            ->setLandingPage($design['landing_block_id']);
        if (!is_dir($directory) && !mkdir($directory,0700,true) && !is_dir($directory)) { throw new RuntimeException('Draft storage unavailable.'); }
        $file = $directory.'/'.hash('sha256',json_encode([$store,$identifier],JSON_THROW_ON_ERROR));
        $identity = [$plan['origin'] ?? null,$delivery['site_id'],$delivery['client_id'],$delivery['domain_id'],$delivery['url_id'],
            $delivery['id'],$delivery['content_item_version_id'],$delivery['source_sha256']];
        $lock = fopen($file.'.lock','c');
        if (!$lock || !flock($lock,LOCK_EX)) { throw new RuntimeException('Cannot lock category destination.'); }
        try {
            if (is_file($file)) {
                $record = json_decode(file_get_contents($file),true,flags:JSON_THROW_ON_ERROR);
                if (($record['identity'] ?? null) !== $identity || empty($record['category_id'])) {
                    throw new RuntimeException('A previous reservation for this category URL requires review.');
                }
                $id = $record['category_id'];
            } else {
                if ($this->rewrites->findOneByData(['store_id'=>$store,'request_path'=>$identifier])
                    || $this->pages->create()->getCollection()->addStoreFilter($store)->addFieldToFilter('identifier',$identifier)->getSize()
                    || $category->getCollection()->setStoreId($store)->addAttributeToFilter('parent_id',$parentId)->addAttributeToFilter('url_key',$key)->getSize()) {
                    throw new DestinationOccupied('The category destination URL is already in use.');
                }
                DraftWriter::record($file,['identity'=>$identity]);
                $this->resource->save($category);
                $id = (string)$category->getId();
                DraftWriter::record($file,['identity'=>$identity,'category_id'=>$id]);
            }
            $saved = $this->categories->get($id,$store);
            if ($saved->getIsActive() || (int)$saved->getParentId() !== $parentId
                || $this->paths->getUrlPathWithSuffix($saved,$store) !== $identifier
                || (string)$saved->getPageLayout() !== $design['page_layout']
                || (string)$saved->getDisplayMode() !== $design['display_mode']
                || (int)$saved->getLandingPage() !== (int)$design['landing_block_id']) {
                throw new RuntimeException('Could not verify the native draft category status and URL.');
            }
            foreach ($fields as $handle) {
                if ((string)$saved->getData($handle) !== (string)$category->getData($handle)) {
                    throw new RuntimeException('Could not verify category field '.$handle.'.');
                }
            }
            return (string)$id;
        } finally { flock($lock,LOCK_UN); fclose($lock); }
    }
}
