<?php

namespace App\Support;

use DOMDocument;
use DOMElement;
use DOMNode;

/**
 * Nettoie le HTML saisi dans l'éditeur (devis, factures, contrats, modèles) avant
 * stockage et avant rendu PDF (SEC-019). Liste blanche de balises et d'attributs :
 * tout le reste (script, iframe, style, img distante, gestionnaires on*, liens
 * javascript:, url() dans les styles) est retiré.
 */
class HtmlSanitizer
{
    private const TAGS = [
        'p', 'br', 'hr', 'div', 'span', 'strong', 'b', 'em', 'i', 'u', 's', 'strike', 'sub', 'sup',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'ul', 'ol', 'li', 'blockquote', 'pre', 'code', 'mark',
        'table', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'colgroup', 'col', 'a',
    ];

    private const ATTRS = ['style', 'class', 'colspan', 'rowspan', 'href', 'align', 'data-type', 'colwidth'];

    public static function clean(?string $html): string
    {
        if ($html === null || trim($html) === '') {
            return '';
        }

        $doc = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $doc->loadHTML(
            '<?xml encoding="UTF-8"><div id="__root">' . $html . '</div>',
            LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD | LIBXML_NONET
        );
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $doc->getElementById('__root');
        if (! $root) {
            return htmlspecialchars(strip_tags($html), ENT_QUOTES, 'UTF-8');
        }

        self::walk($root);

        $out = '';
        foreach ($root->childNodes as $child) {
            $out .= $doc->saveHTML($child);
        }

        return $out;
    }

    private static function walk(DOMNode $node): void
    {
        foreach (iterator_to_array($node->childNodes) as $child) {
            if ($child->nodeType === XML_COMMENT_NODE || $child->nodeType === XML_PI_NODE) {
                $node->removeChild($child);
                continue;
            }

            if (! $child instanceof DOMElement) {
                continue;
            }

            $tag = strtolower($child->tagName);

            if (in_array($tag, ['script', 'style', 'iframe', 'object', 'embed', 'link', 'meta', 'base', 'form', 'svg', 'math', 'template', 'noscript'], true)) {
                $node->removeChild($child);
                continue;
            }

            self::walk($child);

            if (! in_array($tag, self::TAGS, true)) {
                // Balise inconnue : on garde son contenu, pas la balise
                while ($child->firstChild) {
                    $node->insertBefore($child->firstChild, $child);
                }
                $node->removeChild($child);
                continue;
            }

            foreach (iterator_to_array($child->attributes) as $attr) {
                $name  = strtolower($attr->name);
                $value = $attr->value;

                $keep = in_array($name, self::ATTRS, true);
                if ($keep && $name === 'href') {
                    $keep = (bool) preg_match('#^(https?:|mailto:|tel:|\#)#i', trim($value));
                }
                if ($keep && $name === 'style') {
                    $keep = ! preg_match('/url\s*\(|expression\s*\(|@import|javascript:|behavior\s*:/i', $value);
                }

                if (! $keep) {
                    $child->removeAttribute($attr->name);
                }
            }
        }
    }
}
