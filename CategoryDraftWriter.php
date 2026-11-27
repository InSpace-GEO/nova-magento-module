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

    public function create(string $directory, array $delivery, array $plan, int $store, string $identifier, bool $publish = false, bool $allowLiveUpdates = false, ?bool &$active = null, ?string $group = null): string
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
        if ($publish && !$this->resource->getAttribute('is_active')->isScopeStore()) {
            throw new RuntimeException('Category publication requires store-view visibility settings.');
        }
        $fields = ['name','description','meta_title','meta_description'];
        $values = $design['values'] ?? [];
        $html = $values['description'] ?? '';
        $changes = $plan['values'] + array_fill_keys($plan['omit_on_create'],null);
        $regions = array_diff_key($changes,array_flip($fields));
        if ($regions) {
            if (array_key_exists('description',$changes) || array_diff_key($regions,ContentFields::discover($html))) {
                throw new RuntimeException('The category description contains overlapping or unavailable destinations.');
            }
            $values['description'] = ContentFields::replace($html,$regions);
        }
        foreach (array_intersect_key($changes,array_flip($fields)) as $handle=>$value) {
            $value ??= '';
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
        $owner = [...array_slice($identity,0,5),$delivery['content_item_id']];
        $version = $delivery['version_number'];
        $lock = fopen($file.'.lock','c');
        if (!$lock || !flock($lock,LOCK_EX)) { throw new RuntimeException('Cannot lock category destination.'); }
        try {
            if (is_file($file)) {
                $record = json_decode(file_get_contents($file),true,flags:JSON_THROW_ON_ERROR);
                if (empty($record['category_id']) || (isset($record['owner']) && $record['owner'] !== $owner)) {
                    throw new RuntimeException('A previous reservation for this category URL requires review.');
                }
                if ($group !== null && ($record['owner'] ?? null) !== $owner) { throw new RuntimeException('Original source ownership requires review.'); }
                $id = $record['category_id'];
                $updating = $record['identity'] !== $identity || isset($record['pending']);
                if ($updating && (($record['owner'] ?? null) !== $owner || $version <= $record['version']
                    || $identity[6] === $record['identity'][6] || empty($record['complete'])
                    || (isset($record['pending']) && $record['pending']['identity'] !== $identity))) {
                    throw new RuntimeException('The category delivery is stale or belongs to another update.');
                }
                if (!$updating && (isset($record['version']) && $version !== $record['version']
                    || ($record['requested_publish'] ?? $record['publish'] ?? false) !== $publish)) {
                    throw new RuntimeException('The retained category delivery changed.');
                }
            } else {
                if ($this->rewrites->findOneByData(['store_id'=>$store,'request_path'=>$identifier])
                    || $this->pages->create()->getCollection()->addStoreFilter($store)->addFieldToFilter('identifier',$identifier)->getSize()
                    || $category->getCollection()->setStoreId($store)->addAttributeToFilter('parent_id',$parentId)->addAttributeToFilter('url_key',$key)->getSize()) {
                    throw new DestinationOccupied('The category destination URL is already in use.');
                }
                $targets = ContentFields::createdTargets($html,$regions);
                $record = ['identity'=>$identity];
                DraftWriter::pinOriginal($file,$record,$group,$owner,$delivery,'category');
                DraftWriter::record($file,$record);
                $this->resource->save($category);
                $id = (string)$category->getId();
                $record += ['category_id'=>$id,'publish'=>$publish,'owner'=>$owner,'version'=>$version,
                    'design'=>hash('sha256',$html),'targets'=>$targets,'samples'=>ContentFields::samples($values['description'],$targets)];
                DraftWriter::record($file,$record);
            }
            $saved = $this->factory->create()->setStoreId($store);
            $this->resource->load($saved,$id);
            if ((int)$saved->getParentId() !== $parentId
                || $this->paths->getUrlPathWithSuffix($saved,$store) !== $identifier
                || (string)$saved->getPageLayout() !== $design['page_layout']
                || (string)$saved->getDisplayMode() !== $design['display_mode']
                || (int)$saved->getLandingPage() !== (int)$design['landing_block_id']) {
                throw new RuntimeException('Could not verify the native draft category status and URL.');
            }
            $requested = $publish;
            if (!empty($updating)) {
                $existing = $saved->getIsActive() ? 'publish' : 'draft';
                $publish = PublicationPolicy::resolve($delivery,$existing,$existing) === 'publish';
                if (($saved->getIsActive() || $publish) && !$allowLiveUpdates) {
                    throw new RuntimeException('This connection does not allow live category updates.');
                }
            } else {
                $publish = $record['publish'] ?? false;
                if (!$publish && $saved->getIsActive()) {
                    throw new RuntimeException('The draft category was enabled outside NOVA.');
                }
            }
            if ($publish || !empty($updating)) {
                $default = $this->factory->create()->setStoreId(0);
                $this->resource->load($default,$id);
                if ($default->getIsActive()) {
                    throw new RuntimeException('Category visibility changed outside the destination store.');
                }
                $route = $this->rewrites->findOneByData(['store_id'=>$store,'request_path'=>$identifier]);
                if (!$route || $route->getEntityType() !== 'category' || (string)$route->getEntityId() !== (string)$id
                    || (int)$route->getRedirectType() !== 0 || $route->getTargetPath() !== 'catalog/category/view/id/'.$id) {
                    throw new RuntimeException('The storefront URL no longer points to the delivered category.');
                }
            }
            DraftWriter::pinOriginal($file,$record,$group,$owner,$delivery,'category');
            if (!empty($updating)) {
                $after = array_intersect_key($values,$plan['values']);
                $edits = array_intersect_key($regions,$plan['values']);
                if ($edits) {
                    if (isset($record['pending'])) {
                        $after['description'] = $record['pending']['after']['description'];
                    } else {
                        $current = (string)$saved->getDescription();
                        $samples = ContentFields::samples($current,$record['targets'] ?? []);
                        $patch = [];
                        foreach ($edits as $handle=>$value) {
                            if (($record['design'] ?? null) !== hash('sha256',$html) || !isset($samples[$handle])
                                || $samples[$handle] !== ($record['samples'][$handle] ?? null)) {
                                throw new RuntimeException('The mapped category element changed and needs review.');
                            }
                            $patch[$record['targets'][$handle]] = $value;
                        }
                        $after['description'] = ContentFields::replace($current,$patch);
                    }
                }
                $before = [];
                foreach ($after as $field=>$value) {
                    if (!$this->resource->getAttribute($field)->isScopeStore()) {
                        throw new RuntimeException('Category field cannot be updated in one store view.');
                    }
                    $before[$field] = (string)$saved->getData($field);
                }
                if (!isset($record['pending'])) {
                    $record['pending'] = ['identity'=>$identity,'before'=>$before,'after'=>$after,
                        'was_active'=>(bool)$saved->getIsActive(),'active'=>$publish,'version'=>$version];
                    DraftWriter::record($file,$record);
                }
                $pending = $record['pending'];
                if ($after !== $pending['after'] || $version !== $pending['version'] || $publish !== $pending['active']) {
                    throw new RuntimeException('The pending category update changed.');
                }
                if ($before !== $after || (bool)$saved->getIsActive() !== $publish) {
                    if ($before !== $pending['before'] || (bool)$saved->getIsActive() !== $pending['was_active']) {
                        throw new RuntimeException('The category changed during update recovery.');
                    }
                    $saved->addData($after)->setIsActive($publish);
                    $this->resource->save($saved);
                    $this->resource->load($saved,$id);
                }
                if ((bool)$saved->getIsActive() !== $publish) {
                    throw new RuntimeException('Could not verify category visibility after the update.');
                }
                if (array_key_exists('description',$plan['values'])) {
                    $record['targets'] = $record['samples'] = [];
                } elseif ($edits) {
                    $samples = ContentFields::samples((string)$saved->getDescription(),$record['targets']);
                    foreach ($edits as $key=>$value) { $record['samples'][$key] = $samples[$key] ?? null; }
                }
                $record['verified'] = $after;
                $record['identity'] = $identity;
                $record['version'] = $version;
                $record['publish'] = $publish;
                $record['requested_publish'] = $requested;
                unset($record['pending']);
            }
            foreach ($record['verified'] ?? array_intersect_key($values,array_flip($fields)) as $handle=>$expected) {
                if ((string)$saved->getData($handle) !== (string)$expected) {
                    throw new RuntimeException('Could not verify category field '.$handle.'.');
                }
            }
            if ($publish) {
                if (!$saved->getIsActive()) {
                    if (!empty($record['published'])) {
                        throw new RuntimeException('The delivered category was disabled after publication.');
                    }
                    $saved->setIsActive(true);
                    $this->resource->save($saved);
                    $this->resource->load($saved,$id);
                    if (!$saved->getIsActive()) {
                        throw new RuntimeException('Could not verify category publication in the destination store.');
                    }
                }
                $record['published'] = true;
            }
            if (empty($record['complete']) || !empty($updating)) {
                $record['complete'] = true;
                $record['owner'] = $owner;
                $record['version'] = $version;
                DraftWriter::record($file,$record);
            }
            $active = $publish;
            return (string)$id;
        } finally { flock($lock,LOCK_UN); fclose($lock); }
    }
}
