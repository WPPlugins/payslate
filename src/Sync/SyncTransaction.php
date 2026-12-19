<?php

declare(strict_types=1);

namespace PaySlate\Sync;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.

/**
 * One plugin update, from copy to commit, with a way back at every step.
 *
 * An unattended update has nobody watching it. If it half succeeds, the site
 * is left broken and the first person to find out is a customer. So the old
 * files are copied first, the new ones are verified before they are trusted,
 * and anything short of a clean result puts the old ones back.
 *
 * The stage is written down before each step rather than after, so a request
 * that dies mid-update leaves a record of what it was doing and the next run
 * can finish or undo it.
 */
final class SyncTransaction
{
    public const STAGE_COPYING   = 'copying';
    public const STAGE_APPLYING  = 'applying';
    public const STAGE_VERIFYING = 'verifying';

    private string $basename;
    private string $directory;
    private string $state_option;
    private Snapshot $snapshot;

    public function __construct(string $basename, string $state_option)
    {
        $this->basename = $basename;
        $this->directory = dirname($basename);
        $this->state_option = $state_option;
        $this->snapshot = new Snapshot($this->directory);
    }

    /** @return array<string, mixed> */
    public function pending(): array
    {
        $state = get_option($this->state_option, []);
        return is_array($state) && isset($state['id']) ? $state : [];
    }

    /**
     * Copy the current version aside and record what we are about to do.
     *
     * @return string|\WP_Error The transaction id, or why it cannot start.
     */
    public function begin(string $target)
    {
        if ($this->pending() !== []) {
            return new \WP_Error('payslate_update_pending', __('An update is already in progress.', 'payslate'));
        }

        $id = str_replace('-', '', wp_generate_uuid4());
        $this->write([
            'id'         => $id,
            'stage'      => self::STAGE_COPYING,
            'target'     => $target,
            'prior'      => $this->installed_version(),
            'activation' => $this->activation(),
            'started_at' => time(),
        ]);

        try {
            $copied = $this->snapshot->take($id);
        } catch (\Throwable $throwable) {
            $copied = new \WP_Error('payslate_snapshot_failed', $throwable->getMessage());
        }
        if (is_wp_error($copied)) {
            // Nothing was replaced, so leave no state and no half copy behind
            // for the next run to puzzle over.
            $this->snapshot->discard($id);
            $this->clear();
            return $copied;
        }

        $this->stage(self::STAGE_APPLYING);
        return $id;
    }

    /**
     * Accept the new files, or put the old ones back.
     *
     * @return true|\WP_Error
     */
    public function finish(bool $upgraded, string $reason = '')
    {
        $state = $this->pending();
        if ($state === []) {
            return new \WP_Error('payslate_update_none', __('There is no update in progress.', 'payslate'));
        }
        $id = $this->text($state['id'] ?? '');
        $target = $this->text($state['target'] ?? '');

        if (!$upgraded) {
            return $this->undo($id, $reason === '' ? 'the update did not complete' : $reason);
        }

        $this->stage(self::STAGE_VERIFYING);

        // Whatever the upgrader reported, the files decide what runs next.
        $installed = $this->installed_version();
        if ($target !== '' && $installed !== $target) {
            return $this->undo($id, sprintf('expected %s but found %s', $target, $installed));
        }

        // An update that leaves the plugin switched off is not a success.
        $activation = is_array($state['activation'] ?? null) ? $state['activation'] : [];
        if (!$this->restore_activation($activation)) {
            return $this->undo($id, 'the plugin was left deactivated');
        }

        $this->snapshot->discard($id);
        $this->clear();
        return true;
    }

    /**
     * Put the previous version back.
     *
     * @return \WP_Error Always an error: the caller asked for an update and did
     *                   not get one, whether or not the rollback worked.
     */
    public function undo(string $id, string $reason): \WP_Error
    {
        $state = $this->pending();
        $activation = is_array($state['activation'] ?? null) ? $state['activation'] : [];

        $restored = $this->snapshot->restore($id);
        if ($restored) {
            $this->restore_activation($activation);
            $this->snapshot->discard($id);
            $this->clear();
            return new \WP_Error(
                'payslate_update_rolled_back',
                sprintf(
                    /* translators: %s: why the update was refused */
                    __('Update rolled back: %s.', 'payslate'),
                    $reason
                )
            );
        }

        // The rollback failed, so the snapshot is deliberately kept and the
        // state left standing. Losing it would remove the only way back.
        $this->stage('rollback_failed');
        return new \WP_Error(
            'payslate_update_stuck',
            sprintf(
                /* translators: %s: why the update was refused */
                __('Update failed and could not be rolled back: %s.', 'payslate'),
                $reason
            )
        );
    }

    /**
     * Finish or undo whatever a previous request left behind.
     *
     * A run that died between copying and committing leaves the site on an
     * unknown version with a good copy sitting next to it.
     */
    public function recover(): void
    {
        $state = $this->pending();
        if ($state === []) {
            $this->sweep_orphans();
            return;
        }

        $id = $this->text($state['id'] ?? '');
        $stage = $this->text($state['stage'] ?? '');
        $target = $this->text($state['target'] ?? '');

        // Nothing was replaced yet, so there is nothing to undo.
        if ($stage === self::STAGE_COPYING) {
            $this->snapshot->discard($id);
            $this->clear();
            return;
        }

        // It may have landed cleanly before the request died.
        if ($target !== '' && $this->installed_version() === $target) {
            $this->finish(true);
            return;
        }

        $this->undo($id, 'the update was interrupted');
    }

    private function sweep_orphans(): void
    {
        foreach ($this->snapshot->abandoned() as $id) {
            $this->snapshot->discard($id);
        }
    }

    public function installed_version(): string
    {
        require_once ABSPATH . 'wp-admin/includes/plugin.php';
        $file = WP_PLUGIN_DIR . '/' . $this->basename;
        if (!is_readable($file)) {
            return '';
        }
        $data = get_plugin_data($file, false, false);
        return (string) $data['Version'];
    }

    /** @return array{local: bool, index: int, network: bool, network_time: int} */
    public function activation(): array
    {
        $active = get_option('active_plugins', []);
        $active = is_array($active) ? array_values(array_filter($active, 'is_string')) : [];
        $index = array_search($this->basename, $active, true);
        $network = is_multisite() ? get_site_option('active_sitewide_plugins', []) : [];
        $network = is_array($network) ? $network : [];

        return [
            'local'        => $index !== false,
            'index'        => $index === false ? 0 : (int) $index,
            'network'      => isset($network[$this->basename]),
            'network_time' => isset($network[$this->basename]) && is_numeric($network[$this->basename])
                ? (int) $network[$this->basename]
                : 0,
        ];
    }

    /** @param array<string, mixed> $activation */
    public function restore_activation(array $activation): bool
    {
        if ($activation === []) {
            return true;
        }
        $active = get_option('active_plugins', []);
        $active = is_array($active) ? array_values(array_filter($active, 'is_string')) : [];
        $active = array_values(array_diff($active, [$this->basename]));

        if (!empty($activation['local'])) {
            $index = $this->number($activation['index'] ?? 0);
            array_splice($active, min($index, count($active)), 0, [$this->basename]);
        }
        update_option('active_plugins', $active);

        if (is_multisite()) {
            $network = get_site_option('active_sitewide_plugins', []);
            $network = is_array($network) ? $network : [];
            unset($network[$this->basename]);
            if (!empty($activation['network'])) {
                $network[$this->basename] = max(1, $this->number($activation['network_time'] ?? time()));
            }
            update_site_option('active_sitewide_plugins', $network);
        }

        $now = $this->activation();
        return $now['local'] === !empty($activation['local'])
            && $now['network'] === !empty($activation['network']);
    }

    /** @param mixed $value */
    private function text($value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    /** @param mixed $value */
    private function number($value): int
    {
        return is_numeric($value) ? (int) $value : 0;
    }

    private function stage(string $stage): void
    {
        $state = $this->pending();
        if ($state === []) {
            return;
        }
        $state['stage'] = $stage;
        $this->write($state);
    }

    /** @param array<string, mixed> $state */
    private function write(array $state): void
    {
        update_option($this->state_option, $state, false);
    }

    private function clear(): void
    {
        delete_option($this->state_option);
    }
}
