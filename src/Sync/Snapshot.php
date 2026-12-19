<?php

declare(strict_types=1);

namespace PaySlate\Sync;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.

/**
 * A verified copy of a plugin directory, taken before it is replaced.
 *
 * Updating a plugin is destructive: the old files are gone the moment the new
 * ones land. Without a copy there is nothing to go back to, so a bad release
 * leaves a site broken until somebody notices and intervenes by hand.
 *
 * The copy is fingerprinted and compared before it is trusted. A snapshot that
 * silently truncated would be worse than no snapshot at all, because it would
 * be restored with confidence.
 */
final class Snapshot
{
    private const ROOT = '.payslate-update-snapshots';

    private string $directory;

    /** @param string $directory Plugin directory name, such as 'payslate-pro'. */
    public function __construct(string $directory)
    {
        $this->directory = $directory;
    }

    /**
     * Copy the plugin aside and prove the copy is complete.
     *
     * @return string|\WP_Error Absolute path of the snapshot, or why there is none.
     */
    public function take(string $id)
    {
        // copy_dir() works through the filesystem abstraction, which is not
        // set up on a cron request. Without this it fatals on a null.
        if ($this->filesystem() === null) {
            return new \WP_Error(
                'payslate_snapshot_filesystem',
                __('WordPress cannot reach the filesystem to copy the plugin.', 'payslate')
            );
        }

        $source = WP_PLUGIN_DIR . '/' . $this->directory;

        // A symlinked plugin belongs to someone else's checkout. Copying over
        // it would write outside the plugins directory.
        if (!is_dir($source) || is_link($source)) {
            return new \WP_Error(
                'payslate_snapshot_source',
                __('The plugin directory cannot be snapshotted.', 'payslate')
            );
        }

        $before = $this->fingerprint($source);
        if (is_wp_error($before)) {
            return $before;
        }

        // Refuse rather than fill the disk and break the site a second way.
        $free = @disk_free_space(WP_CONTENT_DIR);
        if (is_float($free) && $free < ($before['bytes'] * 2)) {
            return new \WP_Error(
                'payslate_snapshot_space',
                __('There is not enough free space to copy the plugin first.', 'payslate')
            );
        }

        $run = $this->root() . '/' . $id;
        $target = $run . '/' . $this->directory;
        if (!wp_mkdir_p($run)) {
            return new \WP_Error(
                'payslate_snapshot_directory',
                __('The snapshot directory could not be created.', 'payslate')
            );
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        if (copy_dir($source, $target) !== true) {
            $this->discard($id);
            return new \WP_Error('payslate_snapshot_copy', __('The plugin could not be copied.', 'payslate'));
        }

        $after = $this->fingerprint($target);
        if (is_wp_error($after) || $after !== $before) {
            $this->discard($id);
            return new \WP_Error(
                'payslate_snapshot_verify',
                __('The copy did not match the original, so it was discarded.', 'payslate')
            );
        }

        return $target;
    }

    /**
     * Put the snapshot back over the live directory.
     *
     * The live directory is moved aside rather than deleted first, so a
     * failure part way through still leaves something to recover from.
     */
    public function restore(string $id): bool
    {
        $snapshot = $this->root() . '/' . $id . '/' . $this->directory;
        $live = WP_PLUGIN_DIR . '/' . $this->directory;
        if (!is_dir($snapshot)) {
            return false;
        }

        require_once ABSPATH . 'wp-admin/includes/file.php';
        $filesystem = $this->filesystem();
        if ($filesystem === null) {
            return false;
        }

        $aside = $this->root() . '/' . $id . '/replaced';
        if (is_dir($live) && !$filesystem->move($live, $aside, true)) {
            return false;
        }

        // Moved rather than copied. Copying into the plugins directory is
        // refused outright for a plugin distributed through the directory, and
        // a move is the better operation anyway: it is one step, so there is no
        // window where the destination holds half a plugin.
        if (!$filesystem->move($snapshot, $live, true)) {
            // Put the failed version back; a half restored directory is worse
            // than the one that did not work.
            if (is_dir($aside)) {
                $filesystem->move($aside, $live, true);
            }
            return false;
        }
        $filesystem->delete($aside, true);
        return is_readable($live);
    }

    public function discard(string $id): void
    {
        $filesystem = $this->filesystem();
        $run = $this->root() . '/' . $id;
        if ($filesystem !== null && is_dir($run)) {
            $filesystem->delete($run, true);
        }
    }

    /**
     * Snapshots left behind by a run that never finished.
     *
     * @return string[]
     */
    public function abandoned(string $keep_id = ''): array
    {
        $root = $this->root();
        if (!is_dir($root)) {
            return [];
        }
        $found = [];
        foreach ((array) scandir($root) as $entry) {
            if (!is_string($entry) || $entry === '.' || $entry === '..' || $entry === $keep_id) {
                continue;
            }
            if (is_dir($root . '/' . $entry)) {
                $found[] = $entry;
            }
        }
        return $found;
    }

    private function root(): string
    {
        return WP_CONTENT_DIR . '/' . self::ROOT;
    }

    /**
     * File count and total size, which is enough to catch a truncated copy
     * without hashing every byte of a plugin on every update.
     *
     * @return array{files: int, bytes: int}|\WP_Error
     */
    private function fingerprint(string $path)
    {
        if (!is_dir($path)) {
            return new \WP_Error(
                'payslate_snapshot_missing',
                __('The directory to fingerprint is missing.', 'payslate')
            );
        }
        $files = 0;
        $bytes = 0;
        try {
            $iterator = new \RecursiveIteratorIterator(
                new \RecursiveDirectoryIterator($path, \FilesystemIterator::SKIP_DOTS),
                \RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($iterator as $item) {
                if ($item instanceof \SplFileInfo && $item->isFile()) {
                    ++$files;
                    $bytes += (int) $item->getSize();
                }
            }
        } catch (\Throwable $throwable) {
            return new \WP_Error('payslate_snapshot_read', $throwable->getMessage());
        }
        return ['files' => $files, 'bytes' => $bytes];
    }

    private function filesystem(): ?\WP_Filesystem_Base
    {
        global $wp_filesystem;
        require_once ABSPATH . 'wp-admin/includes/file.php';
        if (!($wp_filesystem instanceof \WP_Filesystem_Base)) {
            WP_Filesystem();
        }
        return $wp_filesystem instanceof \WP_Filesystem_Base ? $wp_filesystem : null;
    }
}
