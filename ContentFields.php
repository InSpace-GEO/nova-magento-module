<?php
namespace InSpace\Nova;

use DOMDocument;
use DOMXPath;
use RuntimeException;

final class ContentFields
{
    private static function nodes(string $html): array
    {
        $doc = new DOMDocument();
        if (!$doc->loadHTML('<?xml encoding="UTF-8"><html><body>'.$html.'</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) { return []; }
        $nodes = [];
        $xpath = new DOMXPath($doc);
        foreach ($xpath->query('//body//*[self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6 or self::p or self::li or self::summary][not(*)]') as $node) {
            $text = trim(preg_replace('/\s+/u', ' ', $node->textContent));
            if ($text === '' || str_contains($text, '{{')) { continue; }
            $prefix = preg_match('/^h[1-6]$/', $node->nodeName) ? 'heading_' : 'text_';
            $nodes[$prefix.hash('sha256', $node->getNodePath())] = $node;
        }
        return $nodes;
    }

    public static function discover(string $html): array
    {
        if ($html === '' || strlen($html) > 1048576) { return []; }
        $fields = [];
        foreach (self::nodes($html) as $id => $node) {
            $text = trim(preg_replace('/\s+/u', ' ', $node->textContent));
            $tag = $node->nodeName;
            $fields[$id] = ['tag'=>$tag, 'text'=>$text, 'label'=>strtoupper($tag).' · '.mb_strimwidth($text,0,64,'…')];
        }
        return $fields;
    }

    /** Patch the original byte spans so unrelated Page Builder markup and directives survive serialization. */
    public static function replace(string $html, array $changes): string
    {
        if (!$changes) { return $html; }
        if (strlen($html) > 1048576) { throw new RuntimeException('Page exceeds the supported mapping size.'); }
        $attribute = 'data-nova-'.bin2hex(random_bytes(12));
        $ranges = [];
        $pattern = '~<(h[1-6]|p|li|summary)\b((?:[^<>"\']|"[^"]*"|\'[^\']*\')*)>([^<>]*)</\1\s*>~i';
        $marked = preg_replace_callback($pattern, static function ($m) use (&$ranges,$attribute) {
            $index = count($ranges);
            [$start,$offset] = $m[0];
            $ranges[] = [$offset,strlen($start),$m[3][1],strlen($m[3][0])];
            $tag = '<'.$m[1][0];
            return $tag.' '.$attribute.'="'.$index.'"'.substr($start,strlen($tag));
        }, $html, flags:PREG_OFFSET_CAPTURE);
        if ($marked === null) { throw new RuntimeException('Unable to locate the original page markup.'); }
        $nodes = self::nodes($marked);
        $edits = [];
        foreach ($changes as $id => $value) {
            $node = $nodes[$id] ?? null;
            if (!$node || !$node->hasAttribute($attribute)) { throw new RuntimeException('Mapped page content has changed or cannot be written losslessly.'); }
            [$start,$length,$inner,$innerLength] = $ranges[(int)$node->getAttribute($attribute)];
            if ($value === null) { $edits[] = [$start,$length,'']; }
            else {
                $escaped = htmlspecialchars($value,ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8');
                $edits[] = [$inner,$innerLength,strtr($escaped,['{'=>'&#123;','}'=>'&#125;'])];
            }
        }
        rsort($edits);
        foreach ($edits as [$offset,$length,$replacement]) {
            $html = substr_replace($html,$replacement,$offset,$length);
        }
        return $html;
    }
}
