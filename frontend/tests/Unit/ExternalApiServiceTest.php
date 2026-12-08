<?php

namespace Tests\Unit;

use App\Exceptions\QuickScanRequestFailed;
use App\Services\ExternalApiService;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use ReflectionProperty;
use Tests\TestCase;

class ExternalApiServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_hard_quickscan_response_becomes_a_typed_exception(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('aanvragen/application.xml', '<xml />');
        config()->set('services.quickscan.url', 'https://quickscan.example.test');

        $client = new Client([
            'base_uri' => 'https://quickscan.example.test/',
            'handler' => HandlerStack::create(new MockHandler([
                new Response(503, [], json_encode([
                    'error' => 'budget exhausted',
                    'errors' => [[
                        'code' => 'request_budget_exhausted',
                        'phase' => 'rp_rules',
                        'retryable' => true,
                    ]],
                ])),
            ])),
        ]);
        $service = new ExternalApiService;
        $clientProperty = new ReflectionProperty($service, 'client');
        $clientProperty->setValue($service, $client);

        try {
            $service->fetchApplicationRuleData(
                123,
                'aanvragen/application.xml',
            );
            $this->fail('A hard QuickScan response should throw.');
        } catch (QuickScanRequestFailed $exception) {
            $this->assertSame(123, $exception->applicationId);
            $this->assertSame(503, $exception->statusCode);
            $this->assertSame('request_budget_exhausted', $exception->errorCode);
            $this->assertSame('rp_rules', $exception->phase);
            $this->assertTrue($exception->retryable);
        }
    }

    public function test_application_details_404_is_a_non_retryable_typed_exception(): void
    {
        config()->set('services.quickscan.url', 'https://quickscan.example.test');
        $client = new Client([
            'base_uri' => 'https://quickscan.example.test/',
            'handler' => HandlerStack::create(new MockHandler([
                new Response(404, [], json_encode([
                    'errors' => [[
                        'code' => 'source_not_found',
                        'phase' => 'application_details',
                        'retryable' => false,
                    ]],
                ])),
            ])),
        ]);
        $service = new ExternalApiService;
        (new ReflectionProperty($service, 'client'))->setValue($service, $client);

        try {
            $service->fetchAdditionalApplicationDetails(9999002, 123);
            $this->fail('A missing source application should throw.');
        } catch (QuickScanRequestFailed $exception) {
            $this->assertSame(123, $exception->applicationId);
            $this->assertSame(404, $exception->statusCode);
            $this->assertSame('source_not_found', $exception->errorCode);
            $this->assertFalse($exception->retryable);
        }
    }

    public function test_empty_details_file_is_rejected_without_an_http_request(): void
    {
        Storage::fake('local');
        Storage::disk('local')->put('aanvragen/application.xml', '');
        config()->set('services.quickscan.url', 'https://quickscan.example.test');
        $service = new ExternalApiService;

        try {
            $service->fetchApplicationRuleData(123, 'aanvragen/application.xml');
            $this->fail('An empty details file should throw.');
        } catch (QuickScanRequestFailed $exception) {
            $this->assertSame('empty_xml', $exception->errorCode);
            $this->assertFalse($exception->retryable);
        }
    }

    public function test_empty_application_details_response_is_non_retryable(): void
    {
        config()->set('services.quickscan.url', 'https://quickscan.example.test');
        $client = new Client([
            'base_uri' => 'https://quickscan.example.test/',
            'handler' => HandlerStack::create(new MockHandler([
                new Response(200, [], json_encode(['xml_content' => ''])),
            ])),
        ]);
        $service = new ExternalApiService;
        (new ReflectionProperty($service, 'client'))->setValue($service, $client);

        try {
            $service->fetchAdditionalApplicationDetails(9999002, 123);
            $this->fail('Empty source XML should throw.');
        } catch (QuickScanRequestFailed $exception) {
            $this->assertSame(123, $exception->applicationId);
            $this->assertSame('empty_xml', $exception->errorCode);
            $this->assertFalse($exception->retryable);
        }
    }
}
