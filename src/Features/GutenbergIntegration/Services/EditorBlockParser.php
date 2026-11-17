<?php

namespace ArraySubs\Features\GutenbergIntegration\Services;

defined('ABSPATH') || exit;

/** Resolve legacy JSON types before core serializes template edit responses. */
final class EditorBlockParser
{
    public static $originalClass = \WP_Block_Parser::class;

    public function parse($document)
    {
        $changed = false;
        return EditorContentCompatibility::normalizeBlocks($this->parseOriginal($document), $changed);
    }

    public function parseOriginal($document)
    {
        $class = self::$originalClass;
        $parser = new $class();
        return $parser->parse($document);
    }
}
