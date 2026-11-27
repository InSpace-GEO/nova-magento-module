<?php

namespace InSpace\Nova;

use InvalidArgumentException;
use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory;
use Magento\Store\Model\StoreManagerInterface;

class CategoryExamples
{
    public function __construct(
        private CollectionFactory $collections,
        private CategoryRepositoryInterface $categories,
        private StoreManagerInterface $stores,
        private \Magento\Framework\App\Route\ConfigInterface $routes,
        private \Magento\UrlRewrite\Model\UrlFinderInterface $rewrites
    ) {}

    public function search(int $storeId, string $query): array
    {
        $query = trim($query);
        if (mb_strlen($query) > 200) {
            throw new InvalidArgumentException('Search by category name, URL key or storefront path using up to 200 characters.');
        }
        $collection = $this->collection($storeId)->addAttributeToSelect(['name','url_key'])->addUrlRewriteToResult();
        if ($query !== '') {
            $match = '%'.addcslashes($query, "\\\\%_").'%';
            $filters = [
                ['attribute'=>'name', 'like'=>$match],
                ['attribute'=>'url_key', 'like'=>$match]
            ];
            $rewrite = $this->rewrites->findOneByData(['store_id'=>$storeId,'request_path'=>ltrim($query,'/'),
                'entity_type'=>'category','redirect_type'=>0]);
            if ($rewrite) { $filters[] = ['attribute'=>'entity_id','eq'=>(int)$rewrite->getEntityId()]; }
            $collection->addAttributeToFilter($filters);
        }
        $collection->addAttributeToSort('name')->addAttributeToSort('entity_id')->setPageSize(51);
        $items = [];
        foreach ($collection as $category) {
            if (count($items) === 50) { return ['categories'=>$items,'more'=>true]; }
            $items[] = ['id'=>(int)$category->getId(),'name'=>(string)$category->getName(),
                'path'=>(string)($category->getRequestPath() ?: $category->getUrlKey())];
        }
        return ['categories'=>$items,'more'=>false];
    }

    public function describe(int $storeId, int $categoryId): array
    {
        $category = $this->collection($storeId)->addIdFilter($categoryId)
            ->addAttributeToSelect(['name','description','meta_title','meta_description','display_mode','landing_page','page_layout'])
            ->addUrlRewriteToResult()->getFirstItem();
        if (!$category->getId()) {
            throw new InvalidArgumentException('Choose an active category from this store view.');
        }
        $values = [];
        foreach (['name','description','meta_title','meta_description'] as $field) {
            $values[$field] = (string)$category->getData($field);
        }
        $attributes = CategoryAttributes::fields($category,$storeId);
        if ($attributes) {
            $full = $this->categories->get($categoryId,$storeId);
            foreach ($attributes as &$attribute) { $attribute['text'] = (string)$full->getData($attribute['code']); }
            unset($attribute);
        }
        return [
            'id'=>$categoryId,'store_id'=>$storeId,'parent_id'=>(int)$category->getParentId(),'values'=>$values,
            'request_path'=>(string)$category->getRequestPath(),
            'display_mode'=>(string)$category->getDisplayMode(),'page_layout'=>(string)$category->getPageLayout(),
            'landing_block_id'=>(int)$category->getLandingPage() ?: null,
        ] + ($attributes ? ['attributes'=>$attributes] : []);
    }

    public function siblingRoute(array $example): ?array
    {
        $path = $example['request_path'];
        $storeId = $example['store_id'];
        $store = $this->stores->getStore($storeId);
        if ((int)$store->getRootCategoryId() === $example['parent_id']
            || !preg_match('~^([a-z0-9_-]+(?:/[a-z0-9_-]+)*)/[a-z0-9_-]+(?:\.[a-z0-9_-]+)?$~D',$path,$match)
            || $this->routes->getRouteByFrontName(explode('/',$path,2)[0],'frontend')) {
            return null;
        }
        $rewrite = $this->rewrites->findOneByData(['store_id'=>$storeId,'request_path'=>$path]);
        if (!$rewrite || $rewrite->getEntityType() !== 'category' || (int)$rewrite->getEntityId() !== $example['id']
            || (int)$rewrite->getRedirectType() !== 0 || $rewrite->getTargetPath() !== 'catalog/category/view/id/'.$example['id']) {
            return null;
        }
        return DraftWriter::storefrontPrefix($store,$match[1]);
    }

    private function collection(int $storeId)
    {
        if ($storeId < 1 || !isset($this->stores->getStores()[$storeId])) {
            throw new InvalidArgumentException('Choose a storefront store view.');
        }
        $store = $this->stores->getStore($storeId);
        if (!$store->isActive()) { throw new InvalidArgumentException('Choose an active store view.'); }
        $root = $this->categories->get($store->getRootCategoryId(),$storeId);
        return $this->collections->create()->setStoreId($storeId)
            ->addPathsFilter($root->getPath().'/')->addIsActiveFilter();
    }
}
