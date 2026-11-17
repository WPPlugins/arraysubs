<?php

namespace ArraySubs\Supports\Traits;

defined('ABSPATH') || exit;

/** Keep WooCommerce's translated option fallbacks local to each read. */
trait LocalizedEmailOptions
{
    /**
     * Preserve empty saved options instead of caching a locale's default text.
     *
     * WooCommerce's email instances can be reused after setup_locale() switches
     * languages. Its settings API caches an empty option's fallback value, which
     * would otherwise make a later email reuse the first language. Custom saved
     * subject/heading/content values still pass through the ordinary email
     * filters and remain untouched.
     *
     * @param string $key Option key.
     * @param mixed $empty_value Default value for an empty option.
     * @return mixed
     */
    public function get_option($key, $empty_value = null)
    {
        if ('additional_content' === $key && null === $empty_value) {
            $configured = get_option($this->get_option_key(), []);
            if (!is_array($configured) || !array_key_exists($key, $configured)) {
                $empty_value = $this->get_default_additional_content();
            }
        }

        if (null === $empty_value) {
            return parent::get_option($key, $empty_value);
        }

        if (empty($this->settings)) {
            $this->init_settings();
        }

        $exists = array_key_exists($key, $this->settings);
        $saved = $exists ? $this->settings[$key] : null;

        if ($exists && '' !== $saved) {
            return parent::get_option($key, $empty_value);
        }

        try {
            return parent::get_option($key, $empty_value);
        } finally {
            if ($exists) {
                $this->settings[$key] = $saved;
            } else {
                unset($this->settings[$key]);
            }
        }
    }
}
