<?php

namespace Appsignal\Tests\Unit;

use Appsignal\RecordsMetrics;
use Closure;
use OpenTelemetry\Contrib\Otlp\MetricConverter;

class RecordsMetricsTraitTest extends OpenTelemetryTestCase
{
    public function testSetGaugeRecordsGaugeMetric(): void
    {
        AppsignalMetricsStub::setGauge('cpu_usage', 75.5);

        $metric = $this->findMetricByName('cpu_usage');
        $this->assertNotNull($metric, 'Gauge metric not found');

        $dataPoints = $metric->data->dataPoints; // @phpstan-ignore property.notFound
        $this->assertCount(1, $dataPoints);
        $this->assertEquals(75.5, $dataPoints[0]->value);
    }

    public function testSetGaugeWithIntegerValue(): void
    {
        AppsignalMetricsStub::setGauge('active_connections', 42);

        $metric = $this->findMetricByName('active_connections');
        $this->assertNotNull($metric);

        $dataPoints = $metric->data->dataPoints; // @phpstan-ignore property.notFound
        $this->assertEquals(42, $dataPoints[0]->value);
    }

    public function testAddDistributionValueRecordsHistogramMetric(): void
    {
        AppsignalMetricsStub::addDistributionValue('request_duration', 0.250);

        $metric = $this->findMetricByName('request_duration');
        $this->assertNotNull($metric, 'Histogram metric "request_duration" not found');
        $this->assertEquals('request_duration', $metric->name);

        $dataPoints = $metric->data->dataPoints; // @phpstan-ignore property.notFound
        $this->assertCount(1, $dataPoints);
        $this->assertEquals(1, $dataPoints[0]->count);
        $this->assertEquals(0.250, $dataPoints[0]->sum);
    }

    public function testAddDistributionValueMultipleTimes(): void
    {
        AppsignalMetricsStub::addDistributionValue('response_time', 0.100);
        AppsignalMetricsStub::addDistributionValue('response_time', 0.200);
        AppsignalMetricsStub::addDistributionValue('response_time', 0.300);

        $metric = $this->findMetricByName('response_time');
        $this->assertNotNull($metric);

        $dataPoints = $metric->data->dataPoints; // @phpstan-ignore property.notFound
        $this->assertCount(1, $dataPoints);
        $this->assertEquals(3, $dataPoints[0]->count);
        $this->assertEqualsWithDelta(0.600, $dataPoints[0]->sum, 0.0001);
    }

    public function testIncrementCounterRecordsCounterMetric(): void
    {
        AppsignalMetricsStub::incrementCounter('http_requests', 1);

        $metric = $this->findMetricByName('http_requests');
        $this->assertNotNull($metric, 'Counter metric "http_requests" not found');
        $this->assertEquals('http_requests', $metric->name);

        $dataPoints = $metric->data->dataPoints; // @phpstan-ignore property.notFound
        $this->assertCount(1, $dataPoints);
        $this->assertEquals(1, $dataPoints[0]->value);
    }

    public function testIncrementCounterAccumulatesValues(): void
    {
        AppsignalMetricsStub::incrementCounter('page_views', 5);
        AppsignalMetricsStub::incrementCounter('page_views', 3);

        $metric = $this->findMetricByName('page_views');
        $this->assertNotNull($metric);

        $dataPoints = $metric->data->dataPoints; // @phpstan-ignore property.notFound
        $this->assertCount(1, $dataPoints);
        $this->assertEquals(8, $dataPoints[0]->value);
    }

    public function testDifferentMetricNamesAreIndependent(): void
    {
        AppsignalMetricsStub::incrementCounter('counter_a', 10);
        AppsignalMetricsStub::incrementCounter('counter_b', 20);


        $metricA = $this->findMetricByName('counter_a');
        $metricB = $this->findMetricByName('counter_b');

        $this->assertNotNull($metricA);
        $this->assertNotNull($metricB);

        $this->assertEquals(10, $metricA->data->dataPoints[0]->value); // @phpstan-ignore property.notFound
        $this->assertEquals(20, $metricB->data->dataPoints[0]->value); // @phpstan-ignore property.notFound
    }
    public function testWarnsOnceAboutAMetricNameOutsideTheNamingRulesAndRecordsIt(): void
    {
        $log = $this->captureErrorLog(function () {
            AppsignalMetricsStub::incrementCounter('Checkout Counter', 1);
            AppsignalMetricsStub::incrementCounter('Checkout Counter', 2);
        });

        $this->assertStringContainsString(
            'Appsignal: The metric name "Checkout Counter" does not follow AppSignal\'s metric naming rules, '
                . 'and may not be stored. Metric names are up to 240 lowercase letters, digits, dots and '
                . 'underscores, starting with a letter. See https://docs.appsignal.com/metrics/custom.html#metric-naming',
            $log,
        );
        $this->assertSame(1, substr_count($log, 'The metric name "Checkout Counter"'));

        $metric = $this->findMetricByName('Checkout Counter');
        $this->assertNotNull($metric);
        $this->assertEquals(3, $metric->data->dataPoints[0]->value); // @phpstan-ignore property.notFound
    }

    public function testWarnsAboutMetricNamesOutsideTheNamingRulesForEveryMetricType(): void
    {
        $log = $this->captureErrorLog(function () {
            AppsignalMetricsStub::setGauge('Memory/Usage', 1);
            AppsignalMetricsStub::addDistributionValue("response_time\n", 2);
        });

        $this->assertStringContainsString('The metric name "Memory/Usage" does not follow', $log);
        $this->assertStringContainsString('The metric name "response_time\\n" does not follow', $log);
        $this->assertNotNull($this->findMetricByName('Memory/Usage'));
        $this->assertNotNull($this->findMetricByName("response_time\n"));
    }

    public function testDoesNotWarnAboutMetricNamesFollowingTheNamingRules(): void
    {
        $longest = 'a' . str_repeat('b', 239);

        $log = $this->captureErrorLog(function () use ($longest) {
            AppsignalMetricsStub::incrementCounter('checkout.counter_2', 1);
            AppsignalMetricsStub::incrementCounter($longest, 1);
            AppsignalMetricsStub::incrementCounter($longest . 'c', 1);
        });

        $this->assertStringNotContainsString('checkout.counter_2', $log);
        $this->assertSame(1, substr_count($log, 'The metric name'));
        $this->assertStringContainsString('The metric name "' . $longest . 'c"', $log);
    }

    public function testDropsAMetricNameThatIsNotUtf8(): void
    {
        $log = $this->captureErrorLog(function () {
            AppsignalMetricsStub::incrementCounter('valid_counter', 1);
            AppsignalMetricsStub::incrementCounter("invalid_counter\xFF", 1);
        });

        $this->assertStringContainsString("The metric name \"invalid_counter\u{FFFD}\" does not follow", $log);

        $metrics = $this->getMetrics();
        $this->assertSame(['valid_counter'], array_map(fn($metric) => $metric->name, $metrics));
        $this->assertCount(1, new MetricConverter()->convert($metrics)->getResourceMetrics());
    }

    /**
     * @param Closure(): void $closure
     */
    private function captureErrorLog(Closure $closure): string
    {
        $file = (string) tempnam(sys_get_temp_dir(), 'appsignal');
        $previous = ini_set('error_log', $file);

        try {
            $closure();
        } finally {
            ini_set('error_log', (string) $previous);
        }

        $log = (string) file_get_contents($file);
        unlink($file);

        return $log;
    }
}

class AppsignalMetricsStub
{
    use RecordsMetrics;
}
