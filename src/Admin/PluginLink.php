<?php

declare(strict_types=1);

namespace PaySlate\Admin;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
/**
 * One link on a plugin's row in the plugins screen.
 *
 * A link with an empty URL is legal and renders nothing. That is deliberate:
 * the destinations are built over time, and a declared-but-unbuilt link should
 * disappear rather than send anyone to a 404.
 *
 * Links here never open a new tab. WordPress core does not, and neither does
 * any other plugin on this screen, so doing it would be the odd one out and
 * would open a window the reader never asked for.
 */
final class PluginLink
{
    public string $label;
    public string $url;
    public string $key;
    public string $aria_label;

    /**
     * @param string $aria_label A description that stands on its own. The
     *                           visible label repeats across rows: several
     *                           plugins offer "Settings" and "Docs", so the
     *                           accessible name has to name the plugin.
     */
    public function __construct(string $label, string $url, string $aria_label = '', string $key = '')
    {
        if (trim($label) === '') {
            throw new \InvalidArgumentException('A plugin row link needs a label.');
        }
        $this->label      = $label;
        $this->url        = trim($url);
        $this->aria_label = trim($aria_label);
        $this->key        = $key !== '' ? $key : self::slug($label);
    }

    /**
     * WordPress renders each action inside a span whose class is the array
     * key, so an unkeyed link would ship markup like class="0".
     */
    private static function slug(string $label): string
    {
        $slug = strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $label) ?? '');
        $slug = trim($slug, '-');
        return $slug !== '' ? $slug : 'link';
    }

    public function renderable(): bool
    {
        return $this->url !== '';
    }

    /**
     * The anchor as WordPress expects it in a plugin row.
     *
     * Everything is escaped here rather than at the call site, so a future
     * link cannot be added without escaping.
     */
    public function render(): string
    {
        if (!$this->renderable()) {
            return '';
        }
        if ($this->aria_label === '') {
            return sprintf('<a href="%s">%s</a>', esc_url($this->url), esc_html($this->label));
        }
        return sprintf(
            '<a href="%s" aria-label="%s">%s</a>',
            esc_url($this->url),
            esc_attr($this->aria_label),
            esc_html($this->label)
        );
    }
}
