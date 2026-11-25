<?php
namespace InSpace\Nova;

final class ContentFields
{
    /** Identify scalar text nodes in stored CMS content; storefront widgets and template directives stay outside the mapping. */
    public static function discover(string $html): array
    {
        if ($html === '' || strlen($html) > 1048576) { return []; }
        $doc = new \DOMDocument();
        if (!$doc->loadHTML('<?xml encoding="UTF-8"><html><body>'.$html.'</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) { return []; }
        $xpath = new \DOMXPath($doc);
        $fields = [];
        foreach ($xpath->query('//body//*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6 or self::p or self::li or self::summary][not(*)]') as $node) {
            $text = trim(preg_replace('/\s+/u', ' ', $node->textContent));
            if ($text === '' || str_contains($text, '{{')) { continue; }
            $tag = $node->nodeName;
            $heading = preg_match('/^h[1-6]$/', $tag);
            $id = ($heading ? 'heading_' : 'text_').hash('sha256', $node->getNodePath());
            $fields[$id] = ['tag'=>$tag, 'text'=>$text, 'label'=>strtoupper($tag).' · '.mb_strimwidth($text,0,64,'…')];
        }
        return $fields;
    }
}
