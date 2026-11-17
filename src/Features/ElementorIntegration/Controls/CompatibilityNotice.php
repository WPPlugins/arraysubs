<?php

namespace ArraySubs\Features\ElementorIntegration\Controls;

defined('ABSPATH') || exit;

use Elementor\Control_Raw_Html;

/** Read-only original-rule summary with an explicit local draft conversion. */
class CompatibilityNotice extends Control_Raw_Html
{
    const CONTROL_TYPE = 'arraysubs_compatibility_notice';

    public function get_type()
    {
        return self::CONTROL_TYPE;
    }
}
