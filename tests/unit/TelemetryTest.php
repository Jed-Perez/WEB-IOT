<?php

use App\Core\HttpException;
use App\Core\Telemetry;
use CodeIgniter\Test\CIUnitTestCase;

final class TelemetryTest extends CIUnitTestCase
{
    public function testCalibratedPhIsAcceptedUnchangedIncludingRangeBoundaries(): void
    {
        $calibration = ['calibrated' => true, 'slope' => -5.909091, 'offset' => 21.966591, 'voltage_divider' => 2.0];
        foreach ([0, 4.00, 6.86, 14] as $ph) {
            $values = Telemetry::normalize(['ph' => $ph, 'ph_voltage' => 2.5565, 'diagnostics' => ['ph' => $calibration]]);
            $this->assertSame($ph, $values['ph']);
            $this->assertSame(2.5565, $values['ph_voltage']);
            $this->assertSame(['calibrated' => true, 'calibrated_at' => null] + $calibration, $values['diagnostics']['ph']);
            $this->assertSame($values, Telemetry::normalize($values));
            $this->assertNull($values['tds']);
        }
    }

    public function testCalibrationDoesNotSynthesizeMissingPh(): void
    {
        $values = Telemetry::normalize(['temperature' => 31.8, 'ph_voltage' => 4.6461,
            'diagnostics' => ['ph' => ['calibrated' => true, 'slope' => -5.909091, 'offset' => 21.966591, 'voltage_divider' => 2.0]]]);
        $this->assertNull($values['ph']);
        $this->assertTrue($values['diagnostics']['ph']['calibrated']);
        $this->assertSame(31.8, $values['temperature']);
    }

    public function testInvalidCalibrationMetadataIsRejected(): void
    {
        foreach ([['slope' => 0], ['offset' => '21.966591'], ['offset' => INF], ['voltage_divider' => 0], ['voltage_divider' => -2]] as $metadata) {
            try {
                Telemetry::normalize(['ph' => 6.86, 'diagnostics' => ['ph' => ['calibrated' => true] + $metadata]]);
                $this->fail('Invalid metadata was accepted.');
            } catch (HttpException $exception) {
                $this->assertSame(422, $exception->status);
            }
        }
    }

    public function testFirmwareWithoutTdsIsAccepted(): void
    {
        $values = Telemetry::normalize(['temperature' => 24.5, 'humidity' => 65, 'ph' => 6.1, 'water_temperature' => 22.5]);
        $this->assertSame(6.1, $values['ph']);
        $this->assertSame(22.5, $values['water_temperature']);
        $this->assertNull($values['tds']);
        $this->assertNull($values['tds_voltage']);
    }

    public function testAvailableReadingsSurviveMissingAndNullSensors(): void
    {
        $this->assertSame(
            ['temperature' => 28.5, 'humidity' => 65, 'ph' => null, 'tds' => null, 'ph_voltage' => null, 'tds_voltage' => null, 'water_temperature' => null, 'diagnostics' => null],
            Telemetry::normalize(['temperature' => 28.5, 'humidity' => 65, 'ph' => null])
        );
    }

    public function testZeroWaterTemperatureIsAReading(): void
    {
        $this->assertSame(0, Telemetry::normalize(['water_temperature' => 0])['water_temperature']);
    }

    public function testWaterTemperatureAndCalibrationMetadataArePreserved(): void
    {
        $input = ['water_temperature' => 0, 'diagnostics' => ['ph' => ['calibrated' => false], 'tds' => ['calibrated' => true, 'calibrated_at' => '2026-12-01']]];
        $values = Telemetry::normalize($input);
        $this->assertSame(0, $values['water_temperature']);
        $this->assertFalse($values['diagnostics']['ph']['calibrated']);
        $this->assertSame('2026-12-01', $values['diagnostics']['tds']['calibrated_at']);
        $this->assertSame($values, Telemetry::normalize($values));
    }

    public function testInvalidOrContradictoryDiagnosticsAreRejected(): void
    {
        foreach ([
            ['ph' => ['calibrated' => 'yes']],
            ['ph' => ['calibrated' => true, 'calibrated_at' => '2026-02-30']],
            ['ph' => ['calibrated' => false]],
            'invalid',
        ] as $diagnostics) {
            try {
                Telemetry::normalize(['ph' => 6, 'diagnostics' => $diagnostics]);
                $this->fail('Invalid diagnostics accepted.');
            } catch (HttpException $exception) {
                $this->assertSame(422, $exception->status);
            }
        }
    }

    public function testCompletePayloadStillWorks(): void
    {
        $values = ['temperature' => 24, 'humidity' => 60, 'ph' => 6.2, 'water_temperature' => 22.5];
        $this->assertSame([
            'temperature' => 24, 'humidity' => 60, 'ph' => 6.2, 'tds' => null,
            'ph_voltage' => null, 'tds_voltage' => null, 'water_temperature' => 22.5, 'diagnostics' => null,
        ], Telemetry::normalize($values));
    }

    public function testRawVoltagesCanBeUploadedWithoutCalibratedMeasurements(): void
    {
        $values = Telemetry::normalize(['ph_voltage' => 0, 'tds_voltage' => 1.23]);
        $this->assertSame(0, $values['ph_voltage']);
        $this->assertSame(1.23, $values['tds_voltage']);
        $this->assertNull($values['ph']);
        $this->assertNull($values['tds']);
    }

    public function testEmptyOrInvalidMeasurementsAreRejected(): void
    {
        foreach ([[], ['ph' => null], ['water_temperature' => -1], ['ph' => '6.2'],
            ['humidity' => true], ['temperature' => INF], ['tds' => NAN],
            ['tds' => -1], ['temperature' => 86], ['humidity' => 101], ['ph' => 15],
            ['temperature' => 24, 'tds' => 'uncalibrated'], ['ph_voltage' => 5.3],
            ['tds_voltage' => 3.4], ['tds_voltage' => -1], ['ph_voltage' => '1.23']] as $input) {
            try {
                Telemetry::normalize($input);
                $this->fail('Invalid telemetry was accepted.');
            } catch (HttpException $exception) {
                $this->assertSame(422, $exception->status);
            }
        }
    }
}
