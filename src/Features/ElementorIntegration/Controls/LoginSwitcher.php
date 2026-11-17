<?php

namespace ArraySubs\Features\ElementorIntegration\Controls;

defined('ABSPATH') || exit;

use Elementor\Control_Switcher;

/**
 * Native Elementor switcher whose editor view locks login for access conditions.
 */
class LoginSwitcher extends Control_Switcher
{
    const CONTROL_TYPE = 'arraysubs_login_switcher';

    public function get_type()
    {
        return self::CONTROL_TYPE;
    }
}
