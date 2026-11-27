<?php

use Magento\Catalog\Api\CategoryRepositoryInterface;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\CategoryFactory;
use Magento\Catalog\Model\ProductFactory;
use Magento\Cms\Api\BlockRepositoryInterface;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Cms\Model\BlockFactory;
use Magento\Cms\Model\PageFactory;
use Magento\Framework\App\Bootstrap;
use Magento\Framework\App\State;
use Magento\Framework\Exception\NoSuchEntityException;
use Magento\Store\Model\StoreManagerInterface;

require '/app/app/bootstrap.php';
$services = Bootstrap::create(BP, $_SERVER)->getObjectManager();
$services->get(State::class)->setAreaCode('adminhtml');
$store = $services->get(StoreManagerInterface::class)->getDefaultStoreView();
if (parse_url($store->getBaseUrl(), PHP_URL_HOST) !== '127.0.0.1' || parse_url($store->getBaseUrl(), PHP_URL_PORT) !== 18753) {
    throw new RuntimeException('This fixture requires the local preview store.');
}
$categories = $services->get(CategoryRepositoryInterface::class);
$products = $services->get(ProductRepositoryInterface::class);
$root = $categories->get($store->getRootCategoryId(), 0);
$attributeSetup = $services->get(\Magento\Catalog\Setup\CategorySetupFactory::class)->create();
foreach (['nova_demo_design_advice'=>'Kleuradvies','nova_demo_share_summary'=>'Metabeschrijving'] as $code=>$label) {
    if ($attributeSetup->getAttributeId('catalog_category',$code)) { continue; }
    $attributeSetup->addAttribute('catalog_category',$code,[
        'type'=>'varchar','label'=>$label,'input'=>'text','required'=>false,'visible'=>true,'user_defined'=>true,
        'group'=>'Content','global'=>\Magento\Eav\Model\Entity\Attribute\ScopedAttributeInterface::SCOPE_STORE,
    ]);
    $services->get(\Magento\Eav\Model\Config::class)->clear();
}
foreach ([
    ['demo-kleurstaal', 'Een kleurstaal bekijken', '1column', 'Vergelijk de kleur op verschillende momenten.',
        '<div data-content-type="text" data-appearance="default" data-element="main">Bekijk de staal bij <strong>daglicht</strong> en bij kunstlicht.</div><blockquote>Neem de tijd om beide kleuren te vergelijken.</blockquote>'],
    ['demo-behangbegrippen', 'Begrippen bij het behangen', '1column', 'Een woordenlijst voor het ophangen van fotobehang.',
        '<dl><dt>Patroonrapport</dt><dd>De afstand waarop een patroon zich herhaalt.</dd><dt>Snijmarge</dt><dd>Extra ruimte om de baan op maat te snijden.</dd></dl>'],
    ['demo-montagevraag', 'Een montagevraag stellen', '1column', 'Stuur een vraag naar de montageadviseur.',
        '<p>Leg je vraag voor aan de werkplaats.</p><a href="mailto:montage@example.test?subject=Montageadvies">Mail de montageadviseur</a>'],
    ['demo-materiaalkeuze', 'Wandmaterialen vergelijken', '1column', 'Vergelijk de afwerking en het onderhoud per materiaal.',
        '<table><caption>Materiaaladvies per ruimte</caption><thead><tr><th scope="col">Afwerking</th><th scope="col">Onderhoud</th></tr></thead><tbody><tr><th scope="row">Mat vliesbehang</th><td>Afnemen met een droge doek</td></tr><tr><th scope="row">Afwasbaar vinyl</th><td>Reinigen met een licht vochtige doek</td></tr></tbody></table>'],
    ['wandadvies/kleur-kiezen', 'Een wandkleur kiezen', '1column', 'Beoordeel een kleurstaal bij daglicht.',
        '<article><h2>Vergelijk twee stalen</h2><p>Houd beide stalen naast het raam en bekijk ze ook in de avond.</p></article>'],
    ['demo-advieskaarten', 'Advieskaarten voor wanddecoratie', '2columns-left', 'Kies de handleiding voor jouw project.',
        '<section><h2>Wand opmeten</h2><a href="demo-wandmeting">Bekijk advies</a></section><section><h2>Wand monteren</h2><a href="demo-montageadvies">Bekijk advies</a></section>'],
    ['demo-wandadvies', 'Advies voor een nieuwe wand', '1column', 'Meet de wand voordat je een kleurstaal kiest.',
        '<article><h2>De juiste maat kiezen</h2><p>Bekijk hoe je rekening houdt met een schuine wand.</p><a class="action primary" href="demo-wandmeting"><span>Bekijk de <strong>meetinstructies</strong></span></a></article>'],
    ['demo-montageadvies', 'Montageadvies voor wandbeelden', '1column', 'Bereid de wand en de juiste uitsnede voor.',
        '<article><h2>Voor het aanbrengen</h2><p>Controleer de ondergrond en meet de wand nogmaals op.</p><a href="demo-wandmeting">Bekijk de meetinstructies</a></article>'],
    ['demo-beeldkwaliteit', 'Beeldkwaliteit beoordelen', '1column', 'Controleer het beeld op de drukproef.',
        '<figure><img data-lazy-src="{{view url=\'images/logo.svg\'}}" width="180" alt="Beeld op de drukproef"><figcaption>Bekijk het beeld op ware grootte.</figcaption></figure>'],
    ['demo-drukproef', 'Een drukproef beoordelen', '1column', 'Controleer het logo op de digitale drukproef.',
        '<figure><img src="{{view url=\'images/logo.svg\'}}" width="180" alt="Logo op de drukproef"><figcaption>Controleer de vorm en de vrije ruimte rond het logo.</figcaption></figure>'],
    ['demo-boswand', 'Een boswand kiezen', '1column', 'Een meet- en kleuradvies voor een bosmotief op maat.',
        '<article><h2>Van staal naar wand</h2><p>Leg twee kleurstalen naast het raam en vergelijk ze in ochtend- en avondlicht.</p><h2>Meet de uitsnede</h2><p>Teken deuren en meubels op de schets van de wand.</p><a href="{{store url=\'demo-bosmotieven.html\'}}">Bekijk bosmotieven</a></article>'],
    ['demo-etalage', 'De voorjaarsvitrine opbouwen', '2columns-left', 'Een praktische opstelling voor een seizoensetalage.',
        '<section><h2>Drie presentatieniveaus</h2><p>Combineer een lage sokkel, een losse drager en een rustige achtergrond.</p></section><aside><h2>Checklist</h2><ul><li>Zichtlijn vanaf de straat</li><li>Ruimte rond de producten</li><li>Verlichting na sluitingstijd</li></ul></aside>'],
    ['demo-wandmeting', 'Wandmeting voor behang op maat', '2columns-right', 'Zo bereid je een wandmeting voor.',
        '<section><h2>Opname op locatie</h2><p>Meet links, rechts en in het midden. Noteer plinten en uitstekende delen apart.</p></section><details><summary>Wat leg ik vast?</summary><p>Een schets met afmetingen en een overzichtsfoto.</p></details>'],
] as [$identifier, $heading, $layout, $summary, $body]) {
    $page = $services->get(PageFactory::class)->create();
    if ($page->getCollection()->addFieldToFilter('identifier', $identifier)->getSize()) {
        continue;
    }
    $page->setIdentifier($identifier)->setStores([$store->getId()])->setTitle($heading)->setContentHeading($heading)
        ->setContent($body)->setPageLayout($layout)->setMetaTitle($heading)->setMetaDescription($summary)->setIsActive(true);
    $services->get(PageRepositoryInterface::class)->save($page);
}
$concept = $services->get(PageFactory::class)->create();
if (!$concept->getCollection()->addFieldToFilter('identifier','wandadvies/proefvlak')->getSize()) {
    $concept->setIdentifier('wandadvies/proefvlak')->setStores([$store->getId()])->setTitle('Een proefvlak aanbrengen')
        ->setContentHeading('Advies voor het proefvlak')->setPageLayout('1column')->setIsActive(false)
        ->setContent('<article><h2>De ondergrond testen</h2><p>Laat het <strong>proefvlak</strong> goed drogen.</p><a href="demo-wandmeting">Wand opmeten</a></article>');
    $services->get(PageRepositoryInterface::class)->save($concept);
}
// A block-only landing and conventional product lists exercise different category templates.
$landingBlock = $services->get(BlockFactory::class)->create();
$landingBlock = $landingBlock->getCollection()->addFieldToFilter('identifier','nova-demo-etalagegids')
    ->addStoreFilter($store->getId())->getFirstItem();
if (!$landingBlock->getId()) {
    $landingBlock->setIdentifier('nova-demo-etalagegids')->setTitle('Opbouwadvies voor een seizoensetalage')
        ->setStores([$store->getId()])->setIsActive(true)
        ->setContent('<section><h2>Werk met drie hoogtes</h2><p>Zet het grootste object achteraan en laat tussen de sokkels ruimte vrij.</p>'
            . '<a href="{{store url=\'demo-presentatiemateriaal.html\'}}">Bekijk de presentatiematerialen</a></section>');
    $landingBlock = $services->get(BlockRepositoryInterface::class)->save($landingBlock);
}
foreach ([
    ['demo-proefdrukken', 'Proefdrukken', '<figure><img src="{{view url=\'images/logo.svg\'}}" alt="Voorbeeld van een drukproef" width="180"><figcaption>Controleer de lijnen op de drukproef.</figcaption></figure>', []],
    ['demo-kleurcollectie', 'Kleurcollectie', '<section><h2>Warme tinten</h2><p>Vergelijk twee stalen bij daglicht.</p><a href="/demo-materiaalkeuze">Bekijk de materialen</a></section>', []],
    ['demo-etalagegids', 'Etalagegids', 'Praktische tips voor de inrichting van een winkelraam.', []],
    ['demo-bosmotieven', 'Bosmotieven', 'Wandbeelden in zachte groentinten.', [
        ['NOVA-DEMO-BERK', 'Berkenwand in ochtendlicht', 'Rustig patroon met slanke stammen.', 35],
        ['NOVA-DEMO-DEN', 'Dennenrand in de mist', 'Panoramisch motief voor een brede wand.', 42],
    ]],
    ['demo-presentatiemateriaal', 'Presentatiemateriaal', 'Modulaire dragers voor een seizoensetalage.', [
        ['NOVA-DEMO-SOKKEL', 'Lage etalagesokkel', 'Een houten basis voor kleine objecten.', 59],
        ['NOVA-DEMO-TRAP', 'Presentatietrap met drie niveaus', 'Een compacte opstelling voor smalle vitrines.', 78],
    ]],
] as [$key, $name, $description, $items]) {
    $factory = $services->get(CategoryFactory::class);
    $category = $factory->create()->getCollection()->setStoreId(0)->addAttributeToFilter('url_key', $key)
        ->addAttributeToFilter('parent_id', $root->getId())->getFirstItem();
    if (!$category->getId()) {
        $category = $factory->create()->setStoreId(0)->setName($name)->setUrlKey($key)->setIsActive(true)
            ->setIncludeInMenu(true)->setParentId($root->getId())
            ->setDescription($description)->setMetaTitle($name)->setMetaDescription(strip_tags($description));
        if ($key === 'demo-etalagegids') {
            $category->setDisplayMode(\Magento\Catalog\Model\Category::DM_PAGE)
                ->setLandingPage($landingBlock->getId())->setPageLayout('1column')
                ->setMetaTitle('Een seizoensetalage inrichten')->setMetaDescription('Kies hoogtes en zichtlijnen voor een nieuwe etalage.');
        }
        $category = $categories->save($category);
    }
    $category = $categories->get($category->getId(), 0);
    if ($category->getPath() === $root->getPath()) {
        // Magento appends the entity ID to a pending path in its category save hook.
        $category->setPath($root->getPath() . '/');
        $category->save();
    }
    if ($key === 'demo-kleurcollectie') {
        $view = $categories->get($category->getId(),$store->getId());
        if (!$view->getData('nova_demo_design_advice')) {
            $view->setData('nova_demo_design_advice','Bekijk een kleurstaal bij het raam.');
            $categories->save($view);
        }
        if (!$view->getData('nova_demo_share_summary')) {
            $view->setData('nova_demo_share_summary','Kies een warme tint voor de woonkamer.');
            $categories->save($view);
        }
        $child = $factory->create()->getCollection()->setStoreId(0)->addAttributeToFilter('url_key','oker')
            ->addAttributeToFilter('parent_id',$category->getId())->getFirstItem();
        if (!$child->getId()) {
            $child = $factory->create()->setStoreId(0)->setParentId($category->getId())->setPath($category->getPath().'/')
                ->setName('Okergeel')->setUrlKey('oker')->setIsActive(true)->setIncludeInMenu(true)
                ->setDescription('<h2>Een warme basis</h2><p>Combineer okergeel met onbehandeld hout.</p>');
            $categories->save($child);
        }
        $guide = $factory->create()->getCollection()->setStoreId(0)->addAttributeToFilter('url_key','staaladvies-delen')
            ->addAttributeToFilter('parent_id',$category->getId())->getFirstItem();
        if (!$guide->getId()) {
            $guide = $factory->create()->setStoreId(0)->setParentId($category->getId())->setPath($category->getPath().'/')
                ->setName('Staaladvies delen')->setUrlKey('staaladvies-delen')->setIsActive(true)->setIncludeInMenu(true)
                ->setPageLayout('2columns-right')->setMetaTitle('Kleurstalen vergelijken')
                ->setDescription('<p>Leg de kleurstalen naast elkaar en deel je keuze.</p>')
                ->setData('nova_demo_share_summary','Deel het staaladvies met een huisgenoot.');
            $categories->save($guide);
        }
    }
    foreach ($items as [$sku, $title, $copy, $price]) {
        try {
            $existing = $products->get($sku);
            if (!$existing->getCategoryIds()) {
                $services->get(\Magento\Catalog\Api\CategoryLinkManagementInterface::class)
                    ->assignProductToCategories($sku, [$category->getId()]);
            }
            continue;
        } catch (NoSuchEntityException $e) {
            // Create missing fixtures only so edits made in the preview survive reruns.
        }
        $product = $services->get(ProductFactory::class)->create();
        $product->setAttributeSetId($product->getDefaultAttributeSetId())->setTypeId('simple')->setSku($sku)
            ->setName($title)->setUrlKey(strtolower($sku))->setDescription($copy)->setShortDescription($copy)
            ->setVisibility(4)->setStatus(1)->setPrice($price)->setWeight(1)->setWebsiteIds([$store->getWebsiteId()])
            ->setCategoryIds([$category->getId()])->setStockData(['qty' => 12, 'is_in_stock' => 1]);
        $products->save($product);
        $services->get(\Magento\Catalog\Api\CategoryLinkManagementInterface::class)
            ->assignProductToCategories($sku, [$category->getId()]);
    }
}
