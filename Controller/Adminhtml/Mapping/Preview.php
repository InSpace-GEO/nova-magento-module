<?php
namespace InSpace\Nova\Controller\Adminhtml\Mapping;

use DOMDocument;
use DOMElement;
use DOMNode;
use Magento\Backend\App\Action;
use Magento\Backend\App\Action\Context;
use Magento\Cms\Api\PageRepositoryInterface;
use Magento\Framework\App\Action\HttpGetActionInterface;
use Magento\Framework\Controller\Result\RawFactory;

class Preview extends Action implements HttpGetActionInterface
{
    public const ADMIN_RESOURCE = 'Magento_Cms::page';

    public function __construct(Context $context, private PageRepositoryInterface $pages, private RawFactory $raw)
    {
        parent::__construct($context);
    }

    public function execute()
    {
        $result = $this->raw->create()->setHeader('Content-Type','text/html; charset=UTF-8',true)
            ->setHeader('Cache-Control','private, no-store',true)->setHeader('Referrer-Policy','no-referrer',true)
            ->setHeader('Content-Security-Policy',"default-src 'none'; style-src 'unsafe-inline'; frame-ancestors 'self'; base-uri 'none'; form-action 'none'",true);
        try {
            $page = $this->pages->getById((int)$this->getRequest()->getParam('page_id'));
        } catch (\Magento\Framework\Exception\NoSuchEntityException) {
            return $result->setHttpResponseCode(404)->setContents('Page unavailable.');
        }
        if ($page->isActive()) { return $result->setHttpResponseCode(409)->setContents('The page is enabled. Reload the example picker.'); }

        $source = new DOMDocument();
        $source->loadHTML('<?xml encoding="UTF-8"><html><body>'.$page->getContent().'</body></html>',LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $content = '';
        foreach ($source->getElementsByTagName('body')->item(0)?->childNodes ?? [] as $child) {
            $content .= $this->renderNode($child);
        }
        $heading = htmlspecialchars((string)$page->getContentHeading(),ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8');
        return $result->setContents('<!doctype html><html><head><meta charset="utf-8"><title>Disabled CMS page</title>'
            .'<style>body{margin:2rem auto;padding:0 2rem;max-width:64rem;font:1rem/1.6 system-ui;color:#292929}aside{font-size:.875rem;color:#545454;border-bottom:1px solid #ddd;padding-bottom:.75rem}a{text-decoration:underline}th,td{padding:.4rem;text-align:start}</style></head>'
            .'<body><aside>Disabled page · Saved CMS content. Storefront widgets and theme styling appear on enabled pages.</aside><main>'
            .($heading === '' ? '' : '<h1 class="page-title">'.$heading.'</h1>').'<div class="column main">'.$content.'</div></main></body></html>');
    }

    /** Render stored content without executing directives or making any storefront or admin requests. */
    private function renderNode(DOMNode $node): string
    {
        $escape = static fn (string $text) => htmlspecialchars($text,ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8');
        if ($node instanceof \DOMText) { return $escape($node->nodeValue); }
        if (!$node instanceof DOMElement) { return ''; }
        if ($node->hasAttribute('hidden') || $node->getAttribute('aria-hidden') === 'true') { return ''; }
        $tag = $node->tagName;
        if (in_array($tag,['script','style','template','iframe','object','embed','noscript','svg','math','textarea','select'],true)) { return ''; }
        $children = '';
        foreach ($node->childNodes as $child) { $children .= $this->renderNode($child); }
        if (!in_array($tag,['div','section','article','header','footer','aside','p','h1','h2','h3','h4','h5','h6','br','hr',
            'ul','ol','li','table','thead','tbody','tfoot','th','td','tr','caption','dl','dt','dd','figure','figcaption','blockquote',
            'details','summary','strong','em','b','i','span','u','mark','sup','sub','a','img'],true)) { return $children; }
        $attrs = $tag === 'details' ? ' open' : '';
        if ($tag === 'div' && $node->getAttribute('data-content-type') === 'text' && $node->getAttribute('data-element') === 'main') {
            $attrs = ' data-content-type="text" data-element="main"';
        }
        if ($tag === 'a') { $attrs = ' data-nova-preview-href="'.$escape($node->getAttribute('href')).'"'; }
        if ($tag === 'img') {
            $src = $node->getAttribute('src') ?: $node->getAttribute('data-src') ?: $node->getAttribute('data-lazy-src');
            return '<img alt="'.$escape($node->getAttribute('alt')).'" data-nova-preview-src="'.$escape($src).'">';
        }
        return '<'.$tag.$attrs.'>'.(in_array($tag,['br','hr'],true) ? '' : $children.'</'.$tag.'>');
    }
}
