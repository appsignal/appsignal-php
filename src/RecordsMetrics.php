<?php

namespace Appsignal;

use OpenTelemetry\API\Globals;

trait RecordsMetrics
{
    /** @var array<string, true> */
    private static array $warnedMetricNames = [];

    /**
     * @param array<string, mixed> $tags
     */
    public static function setGauge(string $name, mixed $value, ?array $tags = []): void
    {
        if (!self::checkMetricName($name)) {
            return;
        }

        $meterProvider = Globals::meterProvider();
        $meter = $meterProvider->getMeter('appsignal-php');

        $gauge = $meter->createGauge($name);

        $gauge->record($value, $tags);
    }

    /**
     * @param array<string, mixed> $tags
     */
    public static function addDistributionValue(string $name, mixed $value, ?array $tags = []): void
    {
        if (!self::checkMetricName($name)) {
            return;
        }

        $meterProvider = Globals::meterProvider();
        $meter = $meterProvider->getMeter('appsignal-php');

        $histogram = $meter->createHistogram($name);

        $histogram->record($value, $tags);
    }

    /**
     * @param array<string, mixed> $tags
     */
    public static function incrementCounter(string $name, mixed $value, ?array $tags = []): void
    {
        if (!self::checkMetricName($name)) {
            return;
        }

        $meterProvider = Globals::meterProvider();
        $meter = $meterProvider->getMeter('appsignal-php');

        $counter = $meter->createCounter($name);

        $counter->add($value, $tags);
    }

    private static function checkMetricName(string $name): bool
    {
        if (preg_match('/\A[a-z][a-z0-9._]{0,239}\z/', $name) !== 1 && !isset(self::$warnedMetricNames[$name])) {
            self::$warnedMetricNames[$name] = true;

            // Frameworks such as Laravel turn a triggered warning into an
            // exception, which must not reach the caller.
            error_log(sprintf(
                'Appsignal: The metric name %s does not follow AppSignal\'s metric naming rules, and may not be stored. '
                    . 'Metric names are up to 240 lowercase letters, digits, dots and underscores, starting with a letter. '
                    . 'See https://docs.appsignal.com/metrics/custom.html#metric-naming',
                json_encode($name, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
            ));
        }

        // The OTLP exporter throws on a metric name that is not UTF-8, which
        // fails the export of every metric in the batch.
        return preg_match('//u', $name) === 1;
    }
}
