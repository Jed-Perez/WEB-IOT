<?php
declare(strict_types=1);

namespace App\Core;

final class Telemetry
{
    public static function normalize(array $input): array
    {
        // Measurements are final device readings. Voltage and calibration
        // diagnostics are informational and must never be applied to pH here.
        $ranges = ['temperature' => [-40, 85], 'humidity' => [0, 100], 'ph' => [0, 14], 'tds' => [0, 10000],
            'ph_voltage' => [0, 5.2], 'tds_voltage' => [0, 3.3], 'water_temperature' => [0, 50]];
        $values = [];
        $available = 0;
        foreach ($ranges as $key => [$min, $max]) {
            $value = $input[$key] ?? null;
            if ($value !== null) {
                if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value) || $value < $min || $value > $max) {
                    throw new HttpException(422, "$key must be a number between $min and $max, or null when unavailable.");
                }
                $available++;
            }
            $values[$key] = $value;
        }
        if ($available === 0) throw new HttpException(422, 'Send at least one valid sensor reading.');
        $values['diagnostics'] = self::diagnostics($input['diagnostics'] ?? null);
        foreach (['ph', 'tds'] as $key) {
            if (($values['diagnostics'][$key]['calibrated'] ?? null) === false && $values[$key] !== null) {
                throw new HttpException(422, "$key cannot include a calibrated reading while marked uncalibrated.");
            }
        }
        return $values;
    }

    private static function diagnostics(mixed $input): ?array
    {
        if ($input === null) return null;
        if (!is_array($input)) throw new HttpException(422, 'diagnostics must be an object.');
        $result = [];
        foreach (['ph', 'tds'] as $key) {
            if (!isset($input[$key])) continue;
            $probe = $input[$key];
            if (!is_array($probe) || !is_bool($probe['calibrated'] ?? null)) {
                throw new HttpException(422, "$key diagnostics require a boolean calibrated flag.");
            }
            $date = $probe['calibrated_at'] ?? null;
            if ($date !== null) {
                $parsed = is_string($date) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $date) : false;
                if (!$parsed || $parsed->format('Y-m-d') !== $date) throw new HttpException(422, 'Calibration dates must use YYYY-MM-DD.');
            }
            $result[$key] = ['calibrated' => $probe['calibrated'], 'calibrated_at' => $date];
            if ($key === 'ph') {
                foreach (['slope', 'offset', 'voltage_divider'] as $field) {
                    if (!array_key_exists($field, $probe)) continue;
                    $value = $probe[$field];
                    if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)
                        || ($field === 'voltage_divider' && $value <= 0) || ($field === 'slope' && $value == 0)) {
                        throw new HttpException(422, "ph diagnostics $field must be a finite number with a nonzero slope and positive voltage divider.");
                    }
                    $result[$key][$field] = $value;
                }
            }
        }
        return $result;
    }
}
