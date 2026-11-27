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
    private const LAYOUT_OVERRIDES = ['layout_update_xml','custom_theme','custom_root_template','custom_layout_update_xml',
        'custom_theme_from','custom_theme_to','layout_update_selected'];

    /** Content and SEO values vary between examples that use the same Magento design. */
    public static function layoutIdentity(\Magento\Cms\Api\Data\PageInterface $page): string
    {
        $layout = (string)$page->getPageLayout();
        $overrides = [];
        foreach (self::LAYOUT_OVERRIDES as $field) {
            $value = (string)$page->getData($field);
            if ($value !== '') { $overrides[$field] = $value; }
        }
        return $overrides ? json_encode([$layout,$overrides],JSON_THROW_ON_ERROR) : $layout;
    }

    /** Only the fields copied to new CMS pages belong to a synchronized design. */
    public static function captureExample(\Magento\Cms\Api\Data\PageInterface $page): array
    {
        $fields = [];
        foreach (['title','content_heading','content','meta_title','meta_keywords','meta_description','page_layout',...self::LAYOUT_OVERRIDES] as $field) {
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
        private CategoryDraftWriter $categoryDrafts,
        private \Magento\Framework\App\Route\ConfigInterface $routes
    ) {}

    public function pageStores(\Magento\Cms\Api\Data\PageInterface $page, mixed $selected): array
    {
        $assigned = array_map('intval',(array)$page->getStoreId());
        sort($assigned);
        if ($selected === null || $selected === '') { return $assigned; }
        $id = filter_var($selected,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $store = $this->stores->getStores()[$id] ?? null;
        if (!$id || !$store || !$store->isActive() || (!in_array(0,$assigned,true) && !in_array($id,$assigned,true))) {
            throw new \InvalidArgumentException('Choose an active store view assigned to this CMS page.');
        }
        if ((int)$this->factory->create()->checkIdentifier($page->getIdentifier(),$id) !== (int)$page->getId()) {
            throw new \InvalidArgumentException('This store view serves a different CMS page at the example URL.');
        }
        return [$id];
    }

    /** The editor can offer the parent path of an active CMS page on one identifiable storefront. */
    public function pageRoute(\Magento\Cms\Api\Data\PageInterface $page, ?int $storeId = null): ?array
    {
        $identifier = (string)$page->getIdentifier();
        if (!preg_match('~^([a-z0-9_-]+(?:/[a-z0-9_-]+)*)/[a-z0-9_-]+$~D',$identifier,$match)
            || $this->routes->getRouteByFrontName(explode('/',$identifier,2)[0],'frontend')) { return null; }
        $assigned = $this->pageStores($page,$storeId);
        $views = array_filter($this->stores->getStores(),static fn ($store)=>$store->isActive() &&
            (in_array(0,$assigned,true) || in_array((int)$store->getId(),$assigned,true)));
        if (count($views) !== 1) { return null; }
        $store = reset($views);
        if ($this->hasForeignRewrite((int)$store->getId(),$identifier,(string)$page->getId())) { return null; }
        $route = self::storefrontPrefix($store,$match[1]);
        if ($storeId !== null && $route) {
            // Posting-service routes by path. Store-code query parameters do not distinguish template routes.
            foreach ($this->stores->getStores() as $other) {
                if (!$other->isActive() || (int)$other->getId() === $storeId) { continue; }
                foreach ([false,true] as $secure) {
                    $path = parse_url($other->getBaseUrl('link',$secure),PHP_URL_PATH) ?? '/';
                    if ($path === $route['installation_path']) { return null; }
                }
            }
        }
        return $route;
    }

    public static function storefrontPrefix($store,string $parentPath): ?array
    {
        $base = parse_url($store->getBaseUrl('link',false),PHP_URL_PATH) ?? '/';
        $secure = parse_url($store->getBaseUrl('link',true),PHP_URL_PATH) ?? '/';
        if ($base !== $secure || !preg_match('~^/(?:[A-Za-z0-9_-]+/)*(?:index\.php/(?:[A-Za-z0-9_-]+/)?)?$~D',$base)) { return null; }
        $prefix = $base.$parentPath.'/';
        return strlen($prefix) <= 512 ? ['path_prefix'=>$prefix,'installation_path'=>$base] : null;
    }

    private function hasForeignRewrite(int $storeId,string $identifier,string $pageId): bool
    {
        $rewrite = $this->rewrites->findOneByData(['store_id'=>$storeId,'request_path'=>$identifier]);
        return $rewrite && ($rewrite->getEntityType() !== 'cms-page' || (string)$rewrite->getEntityId() !== $pageId
            || (int)$rewrite->getRedirectType() !== 0 || $rewrite->getTargetPath() !== 'cms/page/view/page_id/'.$pageId);
    }

    /** Validate the original before acknowledging or writing a family delivery. */
    public static function originalGroup(array $delivery): ?string
    {
        $family = $delivery['url_family'] ?? null;
        if ($family === null) { return null; }
        if (!is_array($family) || count($family) !== 4 || !DeliveryPage::decimalId($family['url_group_id'] ?? null)
            || !DeliveryPage::decimalId($family['primary_url_id'] ?? null) || !is_string($family['primary_language'] ?? null)
            || !preg_match('/^[a-z]{2,3}(?:-[a-z0-9]{2,8})*$/iD',$family['primary_language'])
            || !is_string($family['primary_url'] ?? null) || !ContentFields::validLink($family['primary_url'])
            || !is_string($delivery['url'] ?? null) || !is_string($delivery['language'] ?? null)) {
            throw new RuntimeException('The delivery has an invalid URL family.');
        }
        $primary = $family['primary_url'];
        $url = $delivery['url'];
        $relative = parse_url($primary,PHP_URL_SCHEME) === null;
        if (strpbrk($primary,'?#') !== false || preg_match('~(?:^|/)(?:\.|%2e){1,2}(?:/|$)~i',$primary)) {
            throw new RuntimeException('The primary URL in the delivery family is invalid.');
        }
        if ($family['primary_url_id'] !== ($delivery['url_id'] ?? null)) {
            if (strcasecmp($family['primary_language'],str_replace('_','-',$delivery['language'])) === 0
                || (!$relative && rtrim($primary,'/') === rtrim($url,'/'))) {
                throw new RuntimeException('The original URL differs from the delivery family.');
            }
            return null;
        }
        if (strcasecmp($family['primary_language'],str_replace('_','-',$delivery['language'])) !== 0) {
            throw new RuntimeException('The original URL differs from the delivery family.');
        }
        if (!self::matchesPrimaryUrl($primary,$url)) { throw new RuntimeException('The original URL differs from the delivery family.'); }
        return $family['url_group_id'];
    }

    public static function matchesPrimaryUrl(string $primary,string $url): bool
    {
        return parse_url($primary,PHP_URL_SCHEME) !== null ? rtrim($primary,'/') === rtrim($url,'/')
            : rtrim('/'.ltrim($primary,'/'),'/') === rtrim((string)parse_url($url,PHP_URL_PATH),'/');
    }

    /** Called with the destination locked, immediately before reserving or updating the native target. */
    public static function pinOriginal(string $file,array &$record,?string $group,array $owner,array $delivery,string $type,bool $verified = false): void
    {
        if ($group === null) { return; }
        if (isset($record['url_group_id']) && $record['url_group_id'] !== $group) {
            throw new RuntimeException('This original already belongs to another URL family.');
        }
        if (isset($record['original_store'])) { throw new RuntimeException('A regional category cannot become the original.'); }
        if (isset($record['original_page_id'])) { throw new RuntimeException('A regional CMS page cannot become the original.'); }
        $path = self::familyPath(dirname($file),$owner,$group);
        $pin = ['destination'=>basename($file),'owner'=>$owner,'language'=>strtolower(str_replace('_','-',$delivery['language'])),
            'url'=>rtrim($delivery['url'],'/'),'type'=>$type];
        $lock = fopen($path.'.lock','c');
        if (!$lock || !flock($lock,LOCK_EX)) { throw new RuntimeException('Cannot lock the original URL family.'); }
        try {
            if (is_file($path)) {
                if (json_decode(file_get_contents($path),true,flags:JSON_THROW_ON_ERROR) !== $pin) {
                    throw new RuntimeException('This URL family already identifies another original.');
                }
            } else { self::record($path,$pin); }
            if (!isset($record['url_group_id'])) {
                $record['url_group_id'] = $group;
                if ($type === 'cms_page') { $record['family_verified'] = $verified; }
                self::record($file,$record);
            }
        } finally { fclose($lock); }
    }

    public static function familyPath(string $directory,array $owner,string $group): string
    {
        return $directory.'/family-'.hash('sha256',json_encode([$owner[0],$owner[1],$group],JSON_THROW_ON_ERROR));
    }

    /** Find previously delivered content through the same store routing and ownership checks as a native write. */
    public static function findOriginal(string $directory,array $family,array $owner,array $views,string $type): array
    {
        $primary = $family['primary_url'];
        $language = strtolower($family['primary_language']);
        $urls = [$primary=>true];
        if (parse_url($primary,PHP_URL_SCHEME) === null) {
            $urls = [];
            foreach ($views as $view) {
                foreach ($view['bases'] as $base) {
                    $parts = parse_url($base);
                    $authority = $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
                    $urls[$authority.'/'.ltrim($primary,'/')] = true;
                }
            }
        }
        $matches = [];
        $expectedOwner = [...array_slice($owner,0,4),$family['primary_url_id']];
        $idField = $type === 'category' ? 'category_id' : 'page_id';
        foreach (array_keys($urls) as $url) {
            try { [$store,$identifier] = self::resolveStorePath(rtrim($url,'/'),$language,[0],$views); }
            catch (RuntimeException) { continue; }
            $destination = hash('sha256',json_encode([$store,$identifier],JSON_THROW_ON_ERROR));
            $file = $directory.'/'.$destination;
            if (isset($matches[$destination]) || !is_file($file)) { continue; }
            $record = json_decode(file_get_contents($file),true,flags:JSON_THROW_ON_ERROR);
            if (empty($record[$idField]) || array_slice($record['owner'] ?? [],0,5) !== $expectedOwner) { continue; }
            $confirmed = $record['confirmed_url'] ?? DraftDelivery::confirmedPublicationUrl(dirname($directory),$record,$type);
            if ($confirmed === null || !self::matchesPrimaryUrl($primary,$confirmed)
                || (isset($record['confirmed_language']) && $record['confirmed_language'] !== $language)) { continue; }
            $matches[$destination] = ['destination'=>$destination,'owner'=>$record['owner'],'language'=>$language,
                'url'=>$confirmed,'type'=>$type];
        }
        if (count($matches)>1) { throw new RuntimeException('Multiple delivered destinations match this original. Review the store views.'); }
        if (!$matches) { throw new WaitingForOriginal($family); }
        return reset($matches);
    }

    public static function adoptOriginal(string $journal,array $original,string $path,array $pin,string $group): void
    {
        if (!isset($original['url_group_id']) || !is_file($path)) {
            if ((isset($original['confirmed_url']) && $original['confirmed_url'] !== $pin['url'])
                || (isset($original['confirmed_language']) && $original['confirmed_language'] !== $pin['language'])) {
                throw new RuntimeException('The original destination delivery changed during localization.');
            }
            // The member already holds its destination lock. Avoid waiting on a concurrent reverse dependency.
            $lock = fopen($journal.'.lock','c');
            if (!$lock || !flock($lock,LOCK_EX | LOCK_NB)) { throw new RuntimeException('The original destination is being updated.'); }
            try {
                if (json_decode(file_get_contents($journal),true,flags:JSON_THROW_ON_ERROR) !== $original) {
                    throw new RuntimeException('The original destination changed during localization.');
                }
                self::pinOriginal($journal,$original,$group,$pin['owner'],$pin,$pin['type'],true);
            } finally { fclose($lock); }
        }
    }

    private function bindPageFamily(string $file,array &$record,?string $group,array $owner,array $delivery,int $storeId,array $views): void
    {
        $family = $delivery['url_family'] ?? null;
        if ($family === null || $group !== null) {
            self::pinOriginal($file,$record,$group,$owner,$delivery,'cms_page');
            return;
        }
        $path = self::familyPath(dirname($file),$owner,$family['url_group_id']);
        $pin = is_file($path) ? json_decode(file_get_contents($path),true,flags:JSON_THROW_ON_ERROR)
            : self::findOriginal(dirname($file),$family,$owner,$views,'cms_page');
        $primary = $family['primary_url'];
        if ($pin['type'] !== 'cms_page' || $pin['language'] !== strtolower($family['primary_language'])
            || array_slice($pin['owner'],0,5) !== [...array_slice($owner,0,4),$family['primary_url_id']]
            || !self::matchesPrimaryUrl($primary,$pin['url'])) {
            throw new RuntimeException('The URL family identifies a different original CMS page.');
        }
        [$store,$identifier] = self::resolveStorePath($pin['url'],$pin['language'],[0],$views);
        $destination = hash('sha256',json_encode([$store,$identifier],JSON_THROW_ON_ERROR));
        if ($store === $storeId || $destination !== $pin['destination'] || $pin['url'] === rtrim($delivery['url'],'/')) {
            throw new RuntimeException('The original and regional page must resolve to distinct store views.');
        }
        $journal = dirname($file).'/'.$destination;
        $original = is_file($journal) ? json_decode(file_get_contents($journal),true,flags:JSON_THROW_ON_ERROR) : [];
        if (empty($original['page_id']) || ($original['family_verified'] ?? true) === false || isset($original['pending'])) { throw new WaitingForOriginal($family); }
        $page = $this->pages->getById($original['page_id']);
        if ($original['owner'] !== $pin['owner'] || isset($original['original_page_id'])
            || (isset($original['url_group_id']) && $original['url_group_id'] !== $family['url_group_id'])
            || $page->getIdentifier() !== $identifier || array_map('intval',(array)$page->getStoreId()) !== [$store]
            || $this->hasForeignRewrite($store,$identifier,(string)$page->getId())) {
            throw new RuntimeException('The original CMS page or its store assignment changed.');
        }
        $relation = ['original_page_id'=>(string)$page->getId(),'url_group_id'=>$family['url_group_id']];
        if (isset($record['page_id']) || isset($record['url_group_id'])) {
            if (($record['original_page_id'] ?? null) !== $relation['original_page_id'] || ($record['url_group_id'] ?? null) !== $relation['url_group_id']) { throw new RuntimeException('The regional page already belongs to another destination.'); }
        }
        self::adoptOriginal($journal,$original,$path,$pin,$family['url_group_id']);
        // Magento stores localized CMS pages as separate native records. Reserve one per family and store.
        $slot = $path.'-store-'.$storeId;
        $claim = ['destination'=>basename($file),'owner'=>$owner]+$relation;
        $lock = fopen($slot.'.lock','c');
        if (!$lock || !flock($lock,LOCK_EX)) { throw new RuntimeException('Cannot lock the regional CMS page.'); }
        try {
            if (is_file($slot) && json_decode(file_get_contents($slot),true,flags:JSON_THROW_ON_ERROR) !== $claim) {
                throw new RuntimeException('This URL family already has a CMS page in that store view.');
            }
            if (!is_file($slot)) { self::record($slot,$claim); }
            if (!isset($record['original_page_id'])) { $record += $relation; self::record($file,$record); }
        } finally { fclose($lock); }
    }

    public function create(string $directory, array $delivery, array $plan, string $actorId, bool $verify = false, bool $allowPublish = false, bool $allowLiveUpdates = false, ?bool &$active = null): string
    {
        foreach (['client_id','domain_id','url_id','content_item_id','content_item_version_id'] as $key) {
            if (!DeliveryPage::decimalId($delivery[$key] ?? null)) { throw new RuntimeException('Missing delivery source identity.'); }
        }
        $intent = PublicationPolicy::resolve($delivery,'draft');
        $publish = $allowPublish && $intent === 'publish';
        if (!is_int($delivery['version_number'] ?? null) || $delivery['version_number'] < 1
            || (!$publish && $intent !== 'draft')) {
            throw new RuntimeException('Delivery requires a different publication policy.');
        }
        $group = self::originalGroup($delivery);
        $catalog = ($plan['scope'][0] ?? null) === 'catalog_category';
        $actor = $this->users->create()->load($actorId);
        if (!$actor->getId() || !$actor->getIsActive() || !$actor->getRole()->getId()
            || !$this->acl->getAcl()->isAllowed($actor->getRole()->getId(),$catalog ? 'Magento_Catalog::categories' : 'Magento_Cms::save')) {
            throw new RuntimeException($catalog ? 'The posting user cannot save categories.' : 'The posting user cannot save CMS pages.');
        }
        $url = rtrim((string)($delivery['url'] ?? ''),'/');
        $language = strtolower(str_replace('_','-',(string)($delivery['language'] ?? '')));
        $views = [];
        foreach ($this->stores->getStores() as $store) {
            $storeId = (int)$store->getId();
            if (!$store->isActive()) { continue; }
            $views[$storeId] = ['locale'=>$this->config->getValue('general/locale/code',ScopeInterface::SCOPE_STORE,$storeId),
                'bases'=>[$store->getBaseUrl('link',false),$store->getBaseUrl('link',true)]];
        }
        if ($catalog) {
            [$storeId,$identifier] = self::resolveStorePath($url,$language,[$plan['scope'][1]],$views);
            if ($this->routes->getRouteByFrontName(explode('/',$identifier,2)[0],'frontend')) {
                throw new RuntimeException('This URL belongs to a Magento storefront route.');
            }
            return $this->categoryDrafts->create($directory,$delivery,$plan,$storeId,$identifier,$publish,$allowLiveUpdates,$active,$group,$views);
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
        [$storeId,$identifier] = self::resolveStorePath($url,$language,$stores,$views);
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
            $owner = [$plan['origin'] ?? null,$delivery['site_id'],$delivery['client_id'],$delivery['domain_id'],$delivery['url_id'],$delivery['content_item_id']];
            if (is_file($file)) {
                $record = json_decode(file_get_contents($file),true,flags:JSON_THROW_ON_ERROR);
                if (empty($record['page_id']) || (isset($record['owner']) && $record['owner'] !== $owner)) { throw new RuntimeException('A previous reservation for this URL requires review.'); }
                if ($group !== null && ($record['owner'] ?? null) !== $owner) { throw new RuntimeException('Original source ownership requires review.'); }
                $saved = $this->pages->getById($record['page_id']);
                if ($record['identity'] !== $identity || isset($record['pending'])) {
                    if (($record['owner'] ?? null) !== $owner || $delivery['version_number'] <= $record['version']
                        || $identity[3] === $record['identity'][3] || (isset($record['pending']) && $record['pending']['identity'] !== $identity)) {
                        throw new RuntimeException('The delivery version, URL or store view no longer identifies an available update target.');
                    }
                    if ($saved->getIdentifier() !== $identifier || array_map('intval',(array)$saved->getStoreId()) !== [$storeId]) {
                        throw new RuntimeException('The page identifier or store assignment changed.');
                    }
                    if ($this->hasForeignRewrite($storeId,$identifier,(string)$saved->getId())) {
                        throw new RuntimeException('Another URL rewrite owns the page route.');
                    }
                    if ($this->routes->getRouteByFrontName(explode('/',$identifier,2)[0],'frontend')) {
                        throw new RuntimeException('This URL belongs to a Magento storefront route.');
                    }
                    $state = $saved->isActive() ? 'publish' : 'draft';
                    $publish = PublicationPolicy::resolve($delivery,$state,$state) === 'publish';
                    if (($saved->isActive() || $publish) && !$allowLiveUpdates) { throw new RuntimeException('This connection does not allow live page updates.'); }
                    $this->bindPageFamily($file,$record,$group,$owner,$delivery,$storeId,$views);
                    $saved = $this->update($file,$record,$saved,$identity,$plan,$publish,$design);
                    $record['identity'] = $identity;
                    $record['version'] = $delivery['version_number'];
                    unset($record['pending']);
                    $finishUpdate = true;
                } elseif (isset($record['version']) && $record['version'] !== $delivery['version_number']) {
                    throw new RuntimeException('The retained delivery version changed.');
                }
                if (isset($record['verified'])) {
                    $expected = $record['verified'];
                    $publish = $record['active'];
                }
            } else {
                if ($page->getCollection()->addStoreFilter($storeId)->addFieldToFilter('identifier',$identifier)->getSize()
                    || $this->rewrites->findOneByData(['store_id'=>$storeId,'request_path'=>$identifier])) {
                    throw new DestinationOccupied('The destination URL is already in use.');
                }
                $record = ['identity'=>$identity,'owner'=>$owner,'version'=>$delivery['version_number'],
                    'design'=>hash('sha256',(string)$design['content']),'targets'=>ContentFields::createdTargets((string)$design['content'],$changes)];
                $this->bindPageFamily($file,$record,$group,$owner,$delivery,$storeId,$views);
                $this->record($file,$record);
                $saved = $this->pages->save($page);
                $record['page_id'] = $saved->getId();
                $record['samples'] = ContentFields::samples((string)$saved->getContent(),$record['targets']);
                $this->record($file,$record);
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
            $this->bindPageFamily($file,$record,$group,$owner,$delivery,$storeId,$views);
            if ($group !== null && empty($record['family_verified'])) { $record['family_verified'] = true; $finishUpdate = true; }
            if (!empty($finishUpdate) || ($record['confirmed_url'] ?? null) !== $url || ($record['confirmed_language'] ?? null) !== $language) {
                $record['confirmed_url'] = $url;
                $record['confirmed_language'] = $language;
                $this->record($file,$record);
            }
            $active = (bool)$saved->isActive();
            return (string)$saved->getId();
        } finally { flock($lock,LOCK_UN); fclose($lock); }
    }

    public static function resolveStorePath(string $url,string $language,array $scope,array $views): array
    {
        // A more specific storefront path owns its URLs even when that store is outside the layout scope.
        $longest = 0;
        $matches = [];
        foreach ($views as $id=>$view) {
            foreach ($view['bases'] as $configured) {
                $base = rtrim($configured,'/').'/';
                $length = strlen($base);
                if ($length < $longest || !str_starts_with($url.'/',$base)) { continue; }
                if ($length > $longest) {
                    $longest = $length;
                    $matches = [];
                }
                if (!in_array(0,$scope,true) && !in_array($id,$scope,true)) { continue; }
                $locale = strtolower(str_replace('_','-',(string)$view['locale']));
                if ($language === '' || ($language !== $locale && $language !== explode('-',$locale,2)[0])) { continue; }
                $matches[$id] = substr($url,$length);
            }
        }
        if (count($matches) !== 1) { throw new RuntimeException('Destination does not identify a unique store view and locale.'); }
        $id = array_key_first($matches);
        return [$id,$matches[$id]];
    }

    private function update(string $file,array &$record,$saved,array $identity,array $plan,bool $publish,array $design)
    {
        if (!isset($record['pending'])) {
            $html = (string)$saved->getContent();
            $samples = ContentFields::samples($html,$record['targets']);
            $edits = $values = [];
            foreach ($plan['values'] as $key=>$value) {
                if (in_array($key,['title','content_heading','meta_title','meta_description'],true)) {
                    $values[$key] = $value;
                } else {
                    if ($record['design'] !== hash('sha256',(string)$design['content']) || !isset($samples[$key])
                        || $samples[$key] !== ($record['samples'][$key] ?? null)) {
                        throw new RuntimeException('The mapped page element changed and needs review.');
                    }
                    $edits[$record['targets'][$key]] = $value;
                }
            }
            if ($edits) { $values['content'] = ContentFields::replace($html,$edits); }
            $before = [];
            foreach ($values as $key=>$value) { $before[$key] = (string)$saved->getData($key); }
            $record['pending'] = ['identity'=>$identity,'before'=>$before,'after'=>$values,'was_active'=>(bool)$saved->isActive(),'active'=>$publish];
            $this->record($file,$record);
        }
        $pending = $record['pending'];
        $current = [];
        foreach ($pending['after'] as $key=>$value) { $current[$key] = (string)$saved->getData($key); }
        if ($current !== $pending['after'] || (bool)$saved->isActive() !== $pending['active']) {
            if ($current !== $pending['before'] || (bool)$saved->isActive() !== $pending['was_active']) {
                throw new RuntimeException('The page changed during update recovery.');
            }
            $saved->addData($pending['after'])->setIsActive($pending['active']);
            $this->pages->save($saved);
            $saved = $this->pages->getById($saved->getId());
        }
        foreach ($pending['after'] as $key=>$value) {
            if ((string)$saved->getData($key) !== $value) { throw new RuntimeException('Cannot verify the updated CMS page.'); }
        }
        $record['active'] = $pending['active'];
        $record['verified'] = $pending['after'];
        $samples = ContentFields::samples((string)$saved->getContent(),$record['targets']);
        foreach ($plan['values'] as $key=>$value) {
            if (isset($record['targets'][$key])) { $record['samples'][$key] = $samples[$key] ?? null; }
        }
        return $saved;
    }

    public static function record(string $file, array $record): void
    {
        $tmp = tempnam(dirname($file),'draft-');
        try {
            $json = json_encode($record,JSON_THROW_ON_ERROR);
            if (!$tmp || file_put_contents($tmp,$json) !== strlen($json) || !rename($tmp,$file)) { throw new RuntimeException('Cannot persist review page identity.'); }
        } finally { if ($tmp && is_file($tmp)) { unlink($tmp); } }
    }
}
