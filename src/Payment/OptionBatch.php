<?php

declare(strict_types=1);

namespace PaySlate\Payment;

defined('ABSPATH') || exit;

// phpcs:disable PSR1.Files.SideEffects.FoundWithSymbols -- WordPress bootstrap guard is intentional.
final class OptionBatch
{
    /** @param array<string, scalar> $writes */
    public function apply(array $writes): bool
    {
        /** @var array<string, array{exists:bool,value:mixed}> $snapshots */
        $snapshots = [];
        $missing = new \stdClass();

        foreach ($writes as $option => $value) {
            $previous = get_option($option, $missing);
            $snapshots[$option] = [
                'exists' => $previous !== $missing,
                'value'  => $previous,
            ];
        }

        foreach ($writes as $option => $value) {
            $override = apply_filters('payslate_settings_option_write_override', null, $option, $value);
            if ($override === false) {
                $this->restore($snapshots);
                return false;
            }

            update_option($option, $value, false);
            $stored = get_option($option, $missing);
            if ($stored === $missing || !$this->values_match($stored, $value)) {
                $this->restore($snapshots);
                return false;
            }
        }

        return true;
    }

    /**
     * @param mixed  $stored
     * @param scalar $expected
     */
    private function values_match($stored, $expected): bool
    {
        return is_scalar($stored) && (string) $stored === $expected;
    }

    /** @param array<string, array{exists:bool,value:mixed}> $snapshots */
    private function restore(array $snapshots): void
    {
        foreach ($snapshots as $option => $snapshot) {
            if ($snapshot['exists']) {
                update_option($option, $snapshot['value'], false);
                continue;
            }
            delete_option($option);
        }
    }
}
