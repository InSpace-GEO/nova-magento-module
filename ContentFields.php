<?php
namespace InSpace\Nova;

use DOMDocument;
use DOMXPath;
use RuntimeException;

final class ContentFields
{
    private const TEXT_BLOCKS = 'self::h1 or self::h2 or self::h3 or self::h4 or self::h5 or self::h6 or self::p or self::li or self::figcaption or self::summary or self::caption or self::th or self::td or self::dt or self::dd or self::blockquote or (self::div and @data-content-type="text" and @data-element="main")';

    public static function maxLength(string $handle): ?int
    {
        return str_starts_with($handle,'attribute:varchar:') || in_array($handle,['title','content_heading','meta_title','name'],true) ? 255 : null;
    }

    public static function validFormattedDescription(string $html): bool
    {
        if (strlen($html) > 65535 || str_contains(html_entity_decode($html,ENT_QUOTES | ENT_HTML5,'UTF-8'),'{')) { return false; }
        $config = \HTMLPurifier_Config::createDefault();
        $config->set('HTML.Allowed','h1,h2,h3,h4,h5,h6,p,br,strong,b,em,i,a[href|title],ul,ol,li,blockquote,table,caption,thead,tbody,tfoot,tr,th[scope|colspan|rowspan],td[colspan|rowspan]');
        $config->set('URI.AllowedSchemes',['http'=>true,'https'=>true,'mailto'=>true]);
        $config->set('Cache.DefinitionImpl',null);
        return (new \HTMLPurifier($config))->purify($html) === $html;
    }

    public static function assertReplaceableDescription(string $example): void
    {
        if (str_contains($example,'{{') || preg_match('/\bdata-content-type\s*=/i',$example)) {
            throw new RuntimeException('Map individual elements to preserve Page Builder or dynamic category content.');
        }
    }

    private static function nodes(string $html): array
    {
        $doc = new DOMDocument();
        if (!$doc->loadHTML('<?xml encoding="UTF-8"><html><body>'.$html.'</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING)) { return []; }
        $nodes = [];
        $xpath = new DOMXPath($doc);
        $block = self::TEXT_BLOCKS;
        $inline = 'self::strong or self::em or self::b or self::i or self::span or self::u or self::mark or self::sup or self::sub';
        $eligible = $block.' or (('.$inline.') and ancestor::*['.$block.' or self::a])';
        foreach ($xpath->query('//body//*['.$eligible.'][not(*) and not(comment())]') as $node) {
            $text = trim(preg_replace('/\s+/u', ' ', $node->textContent));
            if ($text === '' || str_contains($text, '{{')) { continue; }
            $prefix = preg_match('/^h[1-6]$/', $node->nodeName) ? 'heading_' : 'text_';
            $nodes[$prefix.hash('sha256', $node->getNodePath())] = $node;
        }
        return $nodes;
    }

    public static function validLink(string $value): bool
    {
        if ($value === '' || preg_match('~[\x00-\x20\x7f{}<>"\x5c]|%(?![0-9a-f]{2})~i', $value)
            || str_starts_with($value, '//')) { return false; }
        $parts = parse_url($value);
        if ($parts === false || isset($parts['user']) || isset($parts['pass'])) { return false; }
        return !isset($parts['scheme']) || (in_array(strtolower($parts['scheme']), ['http','https'], true)
            && filter_var($value, FILTER_VALIDATE_URL) !== false);
    }

    public static function validEmail(string $value): bool
    {
        return strlen($value) <= 254 && !preg_match('/[\r\n,]/',$value) && filter_var($value,FILTER_VALIDATE_EMAIL) !== false;
    }

    public static function valueType(string $handle): string
    {
        if (preg_match('/^image_url_(?:lazy_)?[0-9a-f]{64}$/D',$handle)) { return 'url'; }
        if (preg_match('/^link_(email|url)_[0-9a-f]{64}$/D',$handle,$match)) { return $match[1]; }
        return 'text';
    }

    /** Locate link attributes independently of any formatted content inside the anchor. */
    private static function links(string $html): array
    {
        $marker = 'data-nova-'.bin2hex(random_bytes(12));
        $spans = [];
        $pattern = '~<a(?=[\s>])((?:[^<>"\']|"[^"]*"|\'[^\']*\')*)>(?:([^<>]*)</a\s*>)?~i';
        $marked = preg_replace_callback($pattern, static function ($m) use ($marker, &$spans) {
            $index = count($spans);
            $spans[] = [$m[1], $m[2] ?? null];
            return '<a '.$marker.'="'.$index.'"'.substr($m[0][0],2);
        }, $html, flags:PREG_OFFSET_CAPTURE);
        if (!$spans || $marked === null) { return []; }
        $doc = new DOMDocument();
        $doc->loadHTML('<?xml encoding="UTF-8"><html><body>'.$marked.'</body></html>',
            LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $fields = [];
        foreach ((new DOMXPath($doc))->query('//body//a[@'.$marker.']') as $node) {
            [[$attrs,$base],$innerSpan] = $spans[(int)$node->getAttribute($marker)];
            $text = trim(preg_replace('/\s+/u',' ',$node->textContent));
            if ($text === '' || str_contains($text,'{{')) { continue; }
            $hash = hash('sha256',$node->getNodePath());
            $info = ['tag'=>'a','text'=>$text];
            $label = mb_strimwidth($text,0,64,'…');
            if ($innerSpan !== null) {
                [$inner,$start] = $innerSpan;
                $fields['link_text_'.$hash] = [$info + ['label'=>'Link text · '.$label], [$start,strlen($inner)], [$start,strlen($inner)]];
            } elseif ($node->getElementsByTagName('*')->length) {
                $info['formatted'] = true;
            } else {
                continue;
            }
            $href = $node->getAttribute('href');
            $email = null;
            if (stripos($href,'mailto:') === 0) {
                $recipient = substr($href,7,strcspn(substr($href,7),'?#'));
                $email = rawurldecode($recipient);
                if (!self::validEmail($email) || str_contains($href,'{{')) { continue; }
            } elseif (!self::validLink($href)) { continue; }
            $offset = 0;
            $range = null;
            $attr = '~\G\s+([^\s=/"\'<>]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>\x60]+)))?~';
            while (preg_match($attr,$attrs,$part,PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL,$offset)) {
                $offset += strlen($part[0][0]);
                if (strcasecmp($part[1][0],'href') !== 0) { continue; }
                if ($range !== null || ($part[2][1] < 0 && $part[3][1] < 0)) { continue 2; }
                [$raw,$pos] = $part[2][1] >= 0 ? $part[2] : $part[3];
                $range = [[$base+$pos,strlen($raw)],[$base+$part[0][1],strlen($part[0][0])]];
                if ($email !== null) {
                    if (!preg_match('/^mailto:([^?#]*)/i',$raw,$uri) || $uri[1] !== $recipient) { continue 2; }
                    $range[0] = [$base+$pos+7,strlen($uri[1])];
                }
            }
            if ($range && trim(substr($attrs,$offset)) === '') {
                if ($email !== null) {
                    $fields['link_email_'.$hash] = [$info + ['href'=>$href,'email'=>$email,'label'=>'Email address · '.$label], ...$range];
                } else { $fields['link_url_'.$hash] = [$info + ['href'=>$href,'label'=>'Link URL · '.$label], ...$range]; }
            }
        }
        return $fields;
    }

    /** Locate image attributes in the original tag so unrelated markup and directives survive edits. */
    private static function imageFields(string $html): array
    {
        $marker = 'data-nova-'.bin2hex(random_bytes(12));
        $tags = [];
        $marked = preg_replace_callback('~<img(?=[\s/>])((?:[^<>"\']|"[^"]*"|\'[^\']*\')*)>~i', static function ($match) use ($marker,&$tags) {
            $index = count($tags);
            $tags[] = $match[1];
            return '<img '.$marker.'="'.$index.'"'.substr($match[0][0],4);
        },$html,flags:PREG_OFFSET_CAPTURE);
        if (!$tags || $marked === null) { return []; }
        $doc = new DOMDocument();
        $doc->loadHTML('<?xml encoding="UTF-8"><html><body>'.$marked.'</body></html>',LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $fields = [];
        $attribute = '~\G\s+([^\s=/"\'<>]+)(?:\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>\x60]+)))?~';
        $xpath = new DOMXPath($doc);
        foreach ($xpath->query('//body//img[@'.$marker.']') as $node) {
            [$attrs,$base] = $tags[(int)$node->getAttribute($marker)];
            $offset = 0;
            $range = $source = $sourceAttribute = null;
            $lazy = $node->hasAttribute('data-src') || $node->hasAttribute('data-lazy-src');
            $sourceName = $lazy ? ($node->hasAttribute('data-src') ? 'data-src' : 'data-lazy-src') : 'src';
            $sourceCount = 0;
            while (preg_match($attribute,$attrs,$part,PREG_OFFSET_CAPTURE | PREG_UNMATCHED_AS_NULL,$offset)) {
                $offset += strlen($part[0][0]);
                $name = strtolower($part[1][0]);
                if ($name === $sourceName) { $sourceCount++; }
                if (!in_array($name,['alt',$sourceName],true)) { continue; }
                if ($part[2][1] < 0 && $part[3][1] < 0) {
                    if ($name === 'alt') { continue 2; }
                    continue;
                }
                [$raw,$pos] = $part[2][1] >= 0 ? $part[2] : $part[3];
                if ($name === $sourceName) {
                    $source = [$base+$pos,strlen($raw)];
                    $sourceAttribute = [$base+$part[0][1],strlen($part[0][0])];
                } elseif ($range === null) {
                    $range = [$base+$pos,strlen($raw)];
                } else { continue 2; }
            }
            $alt = $node->getAttribute('alt');
            if (!in_array(trim(substr($attrs,$offset)),['','/'],true) || str_contains($alt,'{{')) { continue; }
            $src = $node->getAttribute($sourceName);
            $label = $alt !== '' ? $alt : ($src !== '' ? $src : 'Image');
            $key = 'image_alt_'.hash('sha256',$node->getNodePath());
            $fields[$key] = [['tag'=>'img','text'=>$alt,'src'=>$src,'label'=>'Image description · '.mb_strimwidth($label,0,64,'…')],
                $range ?? [$base,0],$range === null];
            // A responsive set or competing lazy attribute makes the displayed source ambiguous.
            $assetDirective = preg_match("~^\\{\\{(?:view|media)\\s+url=(['\"])[a-zA-Z0-9/_.-]+\\1\\}\\}$~D",$src);
            if ($sourceCount === 1 && $source && ($assetDirective || self::validLink($src)) && !$node->hasAttribute('srcset')
                && !($node->hasAttribute('data-src') && $node->hasAttribute('data-lazy-src'))
                && !$node->hasAttribute('data-srcset') && !$node->hasAttribute('data-lazy-srcset')
                && !$xpath->evaluate('boolean(ancestor::picture/source)',$node)) {
                $key = ($lazy ? 'image_url_lazy_' : 'image_url_').hash('sha256',$node->getNodePath());
                $fields[$key] = [['tag'=>'img','text'=>$src,'alt'=>$alt,'src'=>$src,'label'=>'Image URL · '.mb_strimwidth($label,0,64,'…')],
                    $source,false,$sourceAttribute];
            }
        }
        return $fields;
    }

    /** Link a direct text node in mixed markup to its original byte range. */
    private static function textRuns(string $html): array
    {
        $marker = 'novarun'.bin2hex(random_bytes(12)).':';
        $ranges = [];
        $marked = preg_replace_callback('~(?<=>)([^<>]+)(?=<)~',static function ($match) use ($marker,&$ranges) {
            [$raw,$start] = $match[0];
            if (trim($raw) === '' || str_contains($raw,'{{')) { return $raw; }
            $index = count($ranges);
            $ranges[] = [$raw,$start];
            return $marker.$index.':'.$raw;
        },$html,flags:PREG_OFFSET_CAPTURE);
        if (!$ranges || $marked === null) { return []; }
        $doc = new DOMDocument();
        $doc->loadHTML('<?xml encoding="UTF-8"><html><body>'.$marked.'</body></html>',LIBXML_NONET | LIBXML_NOERROR | LIBXML_NOWARNING);
        $block = self::TEXT_BLOCKS.' or self::a';
        $inline = 'self::span or self::em or self::strong or self::b or self::i or self::u or self::mark or self::sub or self::sup';
        $parents = '//body//*[* and ('.$block.' or (('.$inline.') and ancestor::*['.$block.']))]';
        $fields = [];
        foreach ((new DOMXPath($doc))->query($parents.'/text()') as $node) {
            if (!preg_match('/^'.$marker.'(\d+):/',$node->nodeValue,$prefix)) { continue; }
            [$raw,$start] = $ranges[(int)$prefix[1]];
            $decoded = substr($node->nodeValue,strlen($prefix[0]));
            if ($decoded !== html_entity_decode($raw,ENT_QUOTES | ENT_HTML5,'UTF-8') || str_contains($decoded,'{{')) { continue; }
            $text = trim(preg_replace('/\s+/u',' ',$decoded));
            if ($text === '') { continue; }
            $key = 'text_'.hash('sha256',$node->getNodePath());
            $tag = $node->parentNode->nodeName;
            $fields[$key] = [['tag'=>$tag,'run'=>true,'text'=>$text,'label'=>strtoupper($tag).' · '.mb_strimwidth($text,0,64,'…')],
                $start + strspn($raw," \t\r\n"),strlen(trim($raw," \t\r\n"))];
        }
        return $fields;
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
        return $fields + array_map(static fn ($item) => $item[0], self::links($html) + self::imageFields($html) + self::textRuns($html));
    }

    /** Name mapped regions without sending storefront copy, hrefs or asset paths. */
    public static function templateLabels(array $fields): array
    {
        $labels = $counts = $links = [];
        foreach ($fields as $handle=>$field) {
            if (str_starts_with($handle,'link_')) {
                $node = substr($handle,-64);
                $links[$node] ??= count($links)+1;
                $labels[$handle] = 'Link '.$links[$node].match (self::valueType($handle)) { 'url'=>' URL','email'=>' email address',default=>' text' };
                continue;
            }
            $kind = match ($field['tag']) {
                'img'=>self::valueType($handle) === 'url' ? 'Image URL' : 'Image description', 'div'=>'Page Builder text', 'blockquote'=>'Quotation', 'p'=>'Paragraph', 'li'=>'List item', 'figcaption'=>'Image caption', 'summary'=>'Summary',
                'dt'=>'Definition term','dd'=>'Definition description','caption'=>'Table caption', 'th'=>'Table header', 'td'=>'Table cell',
                default=>strtoupper($field['tag']).(str_starts_with($handle,'heading_') ? ' heading' : ' text'),
            };
            if (!empty($field['run'])) { $kind .= ' fragment'; }
            $counts[$kind] = ($counts[$kind] ?? 0)+1;
            $labels[$handle] = $kind.' '.$counts[$kind];
        }
        return $labels;
    }

    public static function samples(string $html,array $targets): array
    {
        $fields = $targets ? self::discover($html) : [];
        $samples = [];
        foreach ($targets as $key=>$native) {
            if (isset($fields[$native])) { $samples[$key] = $fields[$native]['email'] ?? $fields[$native]['href'] ?? $fields[$native]['text']; }
        }
        return $samples;
    }

    /** Deleting an earlier sibling during creation can change the XPath of a mapped element. */
    public static function createdTargets(string $html, array $changes): array
    {
        $markers = [];
        foreach ($changes as $key=>$value) {
            if ($value === null || $value === '') { continue; }
            $marker = '/nova-field-'.bin2hex(random_bytes(16));
            if (self::valueType($key) === 'email') { $marker = substr($marker,1).'@example.test'; }
            $markers[$marker] = $key;
            $changes[$key] = $marker;
        }
        $targets = [];
        if ($markers) {
            foreach (self::discover(self::replace($html,$changes)) as $native=>$field) {
                $marker = $field['email'] ?? $field['href'] ?? $field['text'];
                if (isset($markers[$marker])) { $targets[$markers[$marker]] = $native; }
            }
        }
        return $targets;
    }

    /** Patch the original byte spans so unrelated Page Builder markup and directives survive serialization. */
    public static function replace(string $html, array $changes): string
    {
        if (!$changes) { return $html; }
        if (strlen($html) > 1048576) { throw new RuntimeException('Page exceeds the supported mapping size.'); }
        $attribute = 'data-nova-'.bin2hex(random_bytes(12));
        $ranges = [];
        $pattern = '~<(h[1-6]|p|div|blockquote|li|figcaption|summary|caption|th|td|dt|dd|strong|em|b|i|span|u|mark|sup|sub)\b((?:[^<>"\']|"[^"]*"|\'[^\']*\')*)>([^<>]*)</\1\s*>~i';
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
        $links = self::links($html);
        $images = self::imageFields($html);
        $runs = self::textRuns($html);
        foreach ($changes as $id => $value) {
            if (isset($runs[$id])) {
                [,$offset,$length] = $runs[$id];
                $escaped = htmlspecialchars($value ?? '',ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8');
                $edits[] = [$offset,$length,strtr($escaped,['{'=>'&#123;','}'=>'&#125;'])];
                continue;
            }
            if (isset($images[$id])) {
                [,[$offset,$length],$insert] = $images[$id];
                if (isset($images[$id][3])) {
                    if ($value === null) { [$offset,$length] = $images[$id][3]; }
                    elseif (!self::validLink($value)) { throw new RuntimeException('Invalid image URL.'); }
                }
                $safe = strtr(htmlspecialchars($value ?? '',ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8'),['{'=>'&#123;','}'=>'&#125;']);
                $edits[] = [$offset,$length,$insert ? ' alt="'.$safe.'"' : $safe];
                continue;
            }
            if (isset($links[$id])) {
                if ($value !== null && isset($links[$id][0]['email'])) {
                    if (!self::validEmail($value)) { throw new RuntimeException('Invalid email destination.'); }
                    $value = str_replace('%40','@',rawurlencode($value));
                } elseif ($value !== null && isset($links[$id][0]['href']) && !self::validLink($value)) {
                    throw new RuntimeException('Invalid destination URL.');
                }
                [$offset,$length] = $links[$id][$value === null ? 2 : 1];
                $safe = htmlspecialchars($value ?? '', ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8');
                $edits[] = [$offset,$length,strtr($safe,['{'=>'&#123;','}'=>'&#125;'])];
                continue;
            }
            $node = $nodes[$id] ?? null;
            if (!$node || !$node->hasAttribute($attribute)) { throw new RuntimeException('Mapped page content has changed or cannot be written losslessly.'); }
            [$start,$length,$inner,$innerLength] = $ranges[(int)$node->getAttribute($attribute)];
            $separator = '';
            if (in_array($node->nodeName,['strong','em','b','i','span','u','mark','sup','sub'],true)) {
                // Inline boundary spaces can be the only separators between neighboring words.
                $raw = substr($html,$inner,$innerLength);
                preg_match('/^\s*/',$raw,$leading);
                preg_match('/\s*$/D',$raw,$trailing);
                $separator = $leading[0].$trailing[0];
                $inner += strlen($leading[0]);
                $innerLength -= strlen($separator);
            }
            // A neighboring mapped text run still needs its native DOM boundary on later deliveries.
            // Preserve table cells and term/description groups when omitting their text.
            $retainBoundary = in_array($node->nodeName,['th','td','dt','dd','div'],true);
            if ($value === null) {
                foreach ([$node->previousSibling,$node->nextSibling] as $sibling) {
                    if ($sibling instanceof \DOMText && isset($changes['text_'.hash('sha256',$sibling->getNodePath())])) {
                        $retainBoundary = true;
                    }
                }
            }
            if ($value === null && !$retainBoundary) { $edits[] = [$start,$length,$separator]; }
            else {
                $escaped = htmlspecialchars($value ?? '',ENT_QUOTES | ENT_SUBSTITUTE,'UTF-8');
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
