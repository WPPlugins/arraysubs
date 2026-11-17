<?php

namespace ArraySubs\Features\QuickProductCreation;

use ArraySubs\Supports\Abstracts\AbstractLoader;

defined('ABSPATH') || exit;

/** Quick subscription product creation from any ArraySubs admin page. */
class Provider extends AbstractLoader
{
    public function __construct()
    {
        $this->classLoader([plugin_dir_path(__FILE__) . 'REST']);
    }
}
