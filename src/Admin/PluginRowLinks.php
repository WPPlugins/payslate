<?php

declare(strict_types=1);

namespace PaySlate\Admin;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
/**
 * Decorates one plugin's row on the plugins screen.
 *
 * Deliberately knows nothing about PaySlate: it is constructed with a plugin
 * basename and its links, so PaySlate and PaySlate Pro share this behaviour
 * instead of carrying a copy each.
 */
final class PluginRowLinks
{
    private string $basename;

    /** @var array<int, PluginLink> */
    private array $actions;

    /** @var array<int, PluginLink> */
    private array $meta;

    /**
     * @param array<int, PluginLink> $actions Prepended before Deactivate.
     * @param array<int, PluginLink> $meta    Appended after View details.
     */
    public function __construct(string $basename, array $actions = [], array $meta = [])
    {
        if (trim($basename) === '') {
            throw new \InvalidArgumentException('A plugin basename is required.');
        }
        $this->basename = $basename;
        $this->actions  = $this->only_links($actions);
        $this->meta     = $this->only_links($meta);

        add_filter('plugin_action_links_' . $basename, [$this, 'action_links']);
        add_filter('plugin_row_meta', [$this, 'row_meta'], 10, 2);
    }

    /**
     * Settings first, then WordPress's own Deactivate and Delete.
     *
     * @param mixed $links
     * @return array<array-key, string>
     */
    public function action_links($links): array
    {
        $existing = $this->only_strings($links);
        $ours     = [];
        foreach ($this->actions as $link) {
            if ($link->renderable()) {
                $ours[$link->key] = $link->render();
            }
        }
        return array_merge($ours, $existing);
    }

    /**
     * Extra links after View details, on this plugin's row only.
     *
     * This filter runs for every row on the screen, so the basename check is
     * what stops PaySlate appending its links to every other plugin listed.
     *
     * @param mixed $meta
     * @param mixed $plugin_file
     * @return array<array-key, string>
     */
    public function row_meta($meta, $plugin_file): array
    {
        $existing = $this->only_strings($meta);
        if (!is_string($plugin_file) || $plugin_file !== $this->basename) {
            return $existing;
        }
        return array_merge($existing, $this->rendered($this->meta));
    }

    /**
     * @param array<int, PluginLink> $links
     * @return array<int, string>
     */
    private function rendered(array $links): array
    {
        $html = [];
        foreach ($links as $link) {
            if ($link->renderable()) {
                $html[] = $link->render();
            }
        }
        return $html;
    }

    /**
     * Keep only real links, whatever a caller actually passed.
     *
     * @param array<array-key, mixed> $links
     * @return array<int, PluginLink>
     */
    private function only_links(array $links): array
    {
        $clean = [];
        foreach ($links as $link) {
            if ($link instanceof PluginLink) {
                $clean[] = $link;
            }
        }
        return $clean;
    }

    /**
     * Another plugin can filter this list first, so nothing is assumed.
     *
     * @param mixed $links
     * @return array<array-key, string>
     */
    private function only_strings($links): array
    {
        if (!is_array($links)) {
            return [];
        }
        $clean = [];
        foreach ($links as $key => $value) {
            if (is_string($value)) {
                $clean[$key] = $value;
            }
        }
        return $clean;
    }
}
