<?php
namespace InSpace\Nova;

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\Data\CategoryInterface;
use Magento\Catalog\Model\Attribute\ScopeOverriddenValue;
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
        private PageFactory $pages,
        private ScopeOverriddenValue $overrides
    ) {}

    private function localizedTarget(string $directory,array $family,array $owner,string $url,int $store,int $parentId,array $views,string $targetFile): array
    {
        $path = DraftWriter::familyPath($directory,$owner,$family['url_group_id']);
        $pin = is_file($path) ? json_decode(file_get_contents($path),true,flags:JSON_THROW_ON_ERROR)
            : DraftWriter::findOriginal($directory,$family,$owner,$views,'category');
        if ($pin['type'] !== 'category' || $pin['language'] !== strtolower($family['primary_language'])
            || array_slice($pin['owner'],0,5) !== [...array_slice($owner,0,4),$family['primary_url_id']]
            || !DraftWriter::matchesPrimaryUrl($family['primary_url'],$pin['url'])) {
            throw new RuntimeException('The URL family identifies a different original category.');
        }
        [$originalStore,$identifier] = DraftWriter::resolveStorePath($pin['url'],$pin['language'],[0],$views);
        $destination = hash('sha256',json_encode([$originalStore,$identifier],JSON_THROW_ON_ERROR));
        if ($destination !== $pin['destination'] || $originalStore === $store || $pin['url'] === rtrim($url,'/')) {
            throw new RuntimeException('The original and translated category must resolve to distinct store views and URLs.');
        }
        $journal = $directory.'/'.$destination;
        $record = is_file($journal) ? json_decode(file_get_contents($journal),true,flags:JSON_THROW_ON_ERROR) : [];
        if (empty($record['complete']) || isset($record['pending'])) { throw new WaitingForOriginal($family); }
        if ($record['owner'] !== $pin['owner'] || (isset($record['url_group_id']) && $record['url_group_id'] !== $family['url_group_id']) || isset($record['original_store'])) {
            throw new RuntimeException('Original category ownership changed.');
        }
        $id = (string)$record['category_id'];
        $source = $this->factory->create()->setStoreId($originalStore);
        $this->resource->load($source,$id);
        $route = $this->rewrites->findOneByData(['store_id'=>$originalStore,'request_path'=>$identifier]);
        if ((string)$source->getId() !== $id || (int)$source->getParentId() !== $parentId
            || (bool)$source->getIsActive() !== $record['publish'] || $this->paths->getUrlPathWithSuffix($source,$originalStore) !== $identifier
            || !$this->isCategoryRoute($route,$id)) {
            throw new RuntimeException('The original category, parent, visibility or storefront URL changed.');
        }
        $slot = $path.'-store-'.$store;
        if (is_file($slot)) {
            $binding = json_decode(file_get_contents($slot),true,flags:JSON_THROW_ON_ERROR);
            if ($binding !== ['destination'=>basename($targetFile),'owner'=>$owner,'category_id'=>$id]) {
                throw new RuntimeException('This family already has a category delivery in the destination store.');
            }
        }
        DraftWriter::adoptOriginal($journal,$record,$path,$pin,$family['url_group_id']);
        return ['category_id'=>$id,'original_store'=>$originalStore,'url_group_id'=>$family['url_group_id']];
    }

    private function isCategoryRoute($route,string $id): bool
    {
        return $route && $route->getEntityType() === 'category' && (string)$route->getEntityId() === $id
            && (int)$route->getRedirectType() === 0 && $route->getTargetPath() === 'catalog/category/view/id/'.$id;
    }

    /** Set only native store-scoped attributes. Reserve the before/after values before the first save. */
    private function localize(string $file,array &$record,$saved,array $after,int $store): void
    {
        $this->overrides->clearAttributesValues(CategoryInterface::class,$saved);
        $before = [];
        foreach ($after as $field=>$value) {
            $before[$field] = (string)$saved->getData($field);
            if ($before[$field] !== $value && !$this->resource->getAttribute($field)->isScopeStore()) {
                throw new RuntimeException('The category field '.$field.' cannot be localized in one store view.');
            }
            if (!isset($record['localization']) && $this->overrides->containsValue(CategoryInterface::class,$saved,$field,$store) && $before[$field] !== $value) {
                throw new RuntimeException('The category already has editorial values for '.$field.' in the destination store view.');
            }
        }
        if ($saved->getIsActive() || !$this->resource->getAttribute('is_active')->isScopeStore()
            || (!isset($record['localization']) && $this->overrides->containsValue(CategoryInterface::class,$saved,'is_active',$store))) {
            throw new RuntimeException('The destination category is already enabled or visibility is shared.');
        }
        if ($before['url_key'] !== $after['url_key'] && $saved->getCollection()->addFieldToFilter('parent_id',$saved->getId())->getSize() > 0) {
            throw new RuntimeException('Changing this category URL would also change descendant storefront URLs.');
        }
        $slot = DraftWriter::familyPath(dirname($file),$record['owner'],$record['url_group_id']).'-store-'.$store;
        $claim = ['destination'=>basename($file),'owner'=>$record['owner'],'category_id'=>$record['category_id']];
        $lock = fopen($slot.'.lock','c');
        if (!$lock || !flock($lock,LOCK_EX)) { throw new RuntimeException('Cannot lock the regional category.'); }
        try {
            if (is_file($slot) && json_decode(file_get_contents($slot),true,flags:JSON_THROW_ON_ERROR) !== $claim) {
                throw new RuntimeException('This family already has a category delivery in the destination store.');
            }
            if (!isset($record['localization'])) {
                $record['localization'] = ['before'=>$before,'after'=>$after];
                DraftWriter::record($file,$record);
            }
            if (!is_file($slot)) { DraftWriter::record($slot,$claim); }
        } finally { fclose($lock); }
        if ($after !== $record['localization']['after']) { throw new RuntimeException('The planned category translation changed.'); }
        if ($before !== $after) {
            if ($before !== $record['localization']['before']) { throw new RuntimeException('The destination category changed during localization.'); }
            foreach ($after as $field=>$value) {
                if ($before[$field] !== $value) { $saved->setData($field,$value); }
            }
            $this->resource->save($saved);
            $this->resource->load($saved,$record['category_id']);
        }
        foreach ($after as $field=>$value) {
            if ((string)$saved->getData($field) !== $value) { throw new RuntimeException('Could not verify translated category field '.$field.'.'); }
        }
        unset($record['localization']);
        $record['localized'] = true;
        DraftWriter::record($file,$record);
    }

    public function create(string $directory, array $delivery, array $plan, int $store, string $identifier, bool $publish = false, bool $allowLiveUpdates = false, ?bool &$active = null, ?string $group = null, array $views = []): string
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
        $formatted = !empty($plan['formatted_description']);
        if ($formatted) { ContentFields::assertReplaceableDescription($html); }
        $changes = $plan['values'] + array_fill_keys($plan['omit_on_create'],null);
        $custom = [];
        $customUpdates = [];
        if (!empty($design['attributes'])) {
            $native = CategoryAttributes::fields($category,$store);
            foreach ($design['attributes'] as $handle=>$captured) {
                if (!isset($native[$handle])) { throw new RuntimeException('A synchronized category attribute changed. Review the layout.'); }
                $code = $native[$handle]['code'];
                $value = array_key_exists($handle,$changes) ? ($changes[$handle] ?? '') : $captured['text'];
                if (!is_string($value) || str_contains($value,'{{') || strip_tags($value) !== $value ||
                    (str_starts_with($handle,'attribute:varchar:') ? mb_strlen($value) > 255 : strlen($value) > 65535)) {
                    throw new RuntimeException('Choose plain text within the native length limit for '.$code.'.');
                }
                $custom[$code] = $value;
                if (array_key_exists($handle,$plan['values'])) { $customUpdates[$code] = $value; }
                unset($changes[$handle]);
            }
        }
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
            $values[$handle] = $handle === 'description' && !$formatted ? htmlspecialchars($value,ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8') : $value;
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
            $translation = isset($delivery['url_family']) && $group === null
                ? $this->localizedTarget($directory,$delivery['url_family'],$owner,$delivery['url'],$store,$parentId,$views,$file) : null;
            if (is_file($file)) {
                $record = json_decode(file_get_contents($file),true,flags:JSON_THROW_ON_ERROR);
                if (empty($record['category_id']) || (isset($record['owner']) && $record['owner'] !== $owner)) {
                    throw new RuntimeException('A previous reservation for this category URL requires review.');
                }
                if ($group !== null && ($record['owner'] ?? null) !== $owner) { throw new RuntimeException('Original source ownership requires review.'); }
                if (isset($record['original_store']) && empty($record['localized']) && !$translation) {
                    throw new RuntimeException('The interrupted translation needs its original URL family.');
                }
                if ($translation && (($record['original_store'] ?? null) !== $translation['original_store']
                    || ($record['url_group_id'] ?? null) !== $translation['url_group_id'] || $record['category_id'] !== $translation['category_id'])) {
                    throw new RuntimeException('The destination already belongs to a different category delivery.');
                }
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
                $route = $this->rewrites->findOneByData(['store_id'=>$store,'request_path'=>$identifier]);
                $siblings = $category->getCollection()->setStoreId($store)->addAttributeToFilter('parent_id',$parentId)->addAttributeToFilter('url_key',$key);
                if ($translation) { $siblings->addFieldToFilter('entity_id',['neq'=>$translation['category_id']]); }
                if (($route && (!$translation || !$this->isCategoryRoute($route,$translation['category_id'])))
                    || $this->pages->create()->getCollection()->addStoreFilter($store)->addFieldToFilter('identifier',$identifier)->getSize()
                    || $siblings->getSize()) { throw new DestinationOccupied('The category destination URL is already in use.'); }
                $targets = ContentFields::createdTargets($html,$regions);
                $record = ['identity'=>$identity];
                if ($translation) {
                    $record += $translation;
                    $id = $translation['category_id'];
                } else {
                    if (count($this->stores->getStores()) > 1) {
                        foreach ($fields as $handle) {
                            if (!$this->resource->getAttribute($handle)->isScopeStore()) {
                                throw new RuntimeException('The category field '.$handle.' cannot be isolated in the destination store view.');
                            }
                            // Magento requires a global name even for a disabled category.
                            $category->setData($handle,$handle === 'name' ? 'NOVA category '.$delivery['url_id'] : '');
                        }
                        $record['store_scoped_content'] = true;
                    }
                    DraftWriter::pinOriginal($file,$record,$group,$owner,$delivery,'category');
                    DraftWriter::record($file,$record);
                    $this->resource->save($category);
                    $id = (string)$category->getId();
                }
                $record += ['category_id'=>$id,'publish'=>$publish,'owner'=>$owner,'version'=>$version,
                    'design'=>hash('sha256',$html),'targets'=>$targets,'samples'=>ContentFields::samples($values['description'],$targets)];
                if ($formatted) { $record['description_digest'] ??= hash('sha256',$values['description']); }
                if (!$translation) { DraftWriter::record($file,$record); }
            }
            $saved = $this->factory->create()->setStoreId($store);
            $this->resource->load($saved,$id);
            if ($translation && empty($record['localized'])) {
                $after = [];
                foreach ([...$fields,'url_key','page_layout','display_mode','landing_page'] as $field) { $after[$field] = (string)$category->getData($field); }
                $this->localize($file,$record,$saved,$after+$custom,$store);
            }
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
                if (!$this->isCategoryRoute($route,(string)$id)) {
                    throw new RuntimeException('The storefront URL no longer points to the delivered category.');
                }
            }
            DraftWriter::pinOriginal($file,$record,$group,$owner,$delivery,'category');
            $creationValues = $custom;
            if (!empty($record['store_scoped_content'])) {
                foreach ($fields as $handle) { $creationValues[$handle] = $values[$handle] ?? ''; }
            }
            if ($creationValues && !$translation && empty($record['complete'])) {
                $this->overrides->clearAttributesValues(CategoryInterface::class,$saved);
                $write = [];
                foreach ($creationValues as $code=>$value) {
                    if ((string)$saved->getData($code) === $value) { continue; }
                    if ($this->overrides->containsValue(CategoryInterface::class,$saved,$code,$store)) {
                        throw new RuntimeException('The category attribute '.$code.' changed during draft creation.');
                    }
                    $write[$code] = $value;
                }
                if ($write) {
                    $saved->addData($write);
                    $this->resource->save($saved);
                    $this->resource->load($saved,$id);
                }
            }
            if (!empty($updating)) {
                $after = array_intersect_key($values,$plan['values']) + $customUpdates;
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
                    if ($formatted && isset($before['description']) && ($record['description_digest'] ?? null) !== hash('sha256',$before['description'])) {
                        throw new RuntimeException('The complete category description changed. Review it before replacing it.');
                    }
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
                if ($formatted && isset($after['description'])) { $record['description_digest'] = hash('sha256',$after['description']); }
                $record['identity'] = $identity;
                $record['version'] = $version;
                $record['publish'] = $publish;
                $record['requested_publish'] = $requested;
                unset($record['pending']);
            }
            $expectedFields = $record['verified'] ?? (array_intersect_key($values,array_flip($fields)) + $custom);
            $suppliedRegions = array_intersect_key($regions,$plan['values']);
            if (!empty($record['complete']) && !isset($record['verified'])) {
                // Captured defaults and creation omissions were verified before the first completion.
                $supplied = $plan['values'] + $customUpdates;
                if ($suppliedRegions) { $supplied['description'] = true; }
                $expectedFields = array_intersect_key($expectedFields,$supplied);
            }
            $samples = array_intersect_key($record['samples'] ?? [],$suppliedRegions);
            if (!empty($record['complete']) && empty($updating) && $suppliedRegions &&
                count($samples) === count($suppliedRegions) && !in_array(null,$samples,true)) {
                $targets = array_intersect_key($record['targets'] ?? [],$suppliedRegions);
                $actual = ContentFields::samples((string)$saved->getDescription(),$targets);
                foreach (array_keys($suppliedRegions) as $handle) {
                    if (!isset($actual[$handle]) || $actual[$handle] !== $samples[$handle]) {
                        throw new RuntimeException('The mapped category element changed and needs review.');
                    }
                }
                unset($expectedFields['description']);
            }
            foreach ($expectedFields as $handle=>$expected) {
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
            $url = rtrim($delivery['url'],'/');
            $language = strtolower(str_replace('_','-',$delivery['language']));
            if (empty($record['complete']) || !empty($updating) || ($record['confirmed_url'] ?? null) !== $url
                || ($record['confirmed_language'] ?? null) !== $language) {
                $record['confirmed_url'] = $url;
                $record['confirmed_language'] = $language;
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
