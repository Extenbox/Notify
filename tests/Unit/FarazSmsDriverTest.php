<?php

namespace Extenbox\Notify\Tests\Unit;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use Extenbox\Notify\Contracts\SmsResponse;
use Extenbox\Notify\Drivers\FarazSms;
use Extenbox\Notify\NotifyManager;
use Extenbox\Notify\Tests\TestCase;

class FarazSmsDriverTest extends TestCase
{
    private array $history = [];

    private function makeDriver(array $responses, array $config = []): FarazSms
    {
        $this->history = [];

        $mock    = new MockHandler($responses);
        $handler = HandlerStack::create($mock);
        $handler->push(Middleware::history($this->history));

        $driver = new FarazSms(array_merge([
            'api_key'        => 'test-faraz-key',
            'sender'         => '3000505',
            'base_url'       => 'https://api.iranpayamak.com',
            'number_format'  => 'english',
        ], $config));

        $client = new Client([
            'handler'  => $handler,
            'base_uri' => 'https://api.iranpayamak.com/',
        ]);

        $reflection = new \ReflectionProperty($driver, 'client');
        $reflection->setAccessible(true);
        $reflection->setValue($driver, $client);

        return $driver;
    }

    private function lastRequest(): Request
    {
        $this->assertNotEmpty($this->history);

        return $this->history[array_key_last($this->history)]['request'];
    }

    private function lastJsonBody(): array
    {
        $body = (string) $this->lastRequest()->getBody();
        $decoded = json_decode($body, true);

        $this->assertIsArray($decoded);

        return $decoded;
    }

    private function successSendResponse(int $id = 12345): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'status'  => 'success',
            'message' => '',
            'data'    => [
                'id'     => $id,
                'type'   => 'simple',
                'status' => 'in-queue',
            ],
        ]));
    }

    /** @test */
    public function it_returns_correct_driver_name(): void
    {
        $driver = $this->makeDriver([]);
        $this->assertEquals('farazsms', $driver->getName());
    }

    /** @test */
    public function send_normal_posts_simple_sms_payload_and_returns_success(): void
    {
        $driver = $this->makeDriver([$this->successSendResponse()]);

        $response = $driver->sendNormal('09120000000', 'Message text');

        $this->assertInstanceOf(SmsResponse::class, $response);
        $this->assertTrue($response->isSuccessful());
        $this->assertEquals(12345, $response->data['id'] ?? null);

        $request = $this->lastRequest();
        $this->assertEquals('POST', $request->getMethod());
        $this->assertEquals('/ws/v1/sms/simple', $request->getUri()->getPath());
        $this->assertEquals([
            'text'          => 'Message text',
            'recipients'    => ['09120000000'],
            'line_number'   => '3000505',
            'number_format' => 'english',
        ], $this->lastJsonBody());
    }

    /** @test */
    public function send_normal_accepts_multiple_recipients_and_normalizes_numbers(): void
    {
        $driver = $this->makeDriver([$this->successSendResponse(77)]);

        $response = $driver->sendNormal(['9120000000', '989120000001', '0912-000-0002'], 'Bulk text');

        $this->assertTrue($response->isSuccessful());
        $this->assertEquals(
            ['09120000000', '09120000001', '09120000002'],
            $this->lastJsonBody()['recipients']
        );
    }

    /** @test */
    public function send_pattern_posts_pattern_payload_and_returns_success(): void
    {
        $driver = $this->makeDriver([$this->successSendResponse(99)]);

        $response = $driver->sendPattern('09120000000', 'pattern_code', ['code' => '12345']);

        $this->assertTrue($response->isSuccessful());

        $request = $this->lastRequest();
        $this->assertEquals('POST', $request->getMethod());
        $this->assertEquals('/ws/v1/sms/pattern', $request->getUri()->getPath());
        $this->assertEquals([
            'code'          => 'pattern_code',
            'recipient'     => '09120000000',
            'attributes'    => ['code' => '12345'],
            'line_number'   => '3000505',
            'number_format' => 'english',
        ], $this->lastJsonBody());
    }

    /** @test */
    public function send_pattern_uses_first_recipient_when_given_an_array(): void
    {
        $driver = $this->makeDriver([$this->successSendResponse()]);

        $driver->sendPattern(['09120000000', '09120000001'], 'otp', ['code' => 12345]);

        $body = $this->lastJsonBody();
        $this->assertEquals('09120000000', $body['recipient']);
        $this->assertEquals(['code' => '12345'], $body['attributes']);
    }

    /** @test */
    public function credit_gets_account_balance(): void
    {
        $payload = [
            'status'  => 'success',
            'message' => null,
            'data'    => [
                'balanceAmount' => 5000,
                'balanceCount'  => 25,
                'details'       => [
                    ['count' => 25, 'rate' => 200, 'amount' => 5000],
                ],
            ],
        ];

        $driver = $this->makeDriver([
            new Response(200, ['Content-Type' => 'application/json'], json_encode($payload)),
            new Response(200, ['Content-Type' => 'application/json'], json_encode($payload)),
        ]);

        $result = $driver->credit();

        $request = $this->lastRequest();
        $this->assertEquals('GET', $request->getMethod());
        $this->assertEquals('/ws/v1/account/balance', $request->getUri()->getPath());
        $this->assertEquals('success', $result['status']);
        $this->assertEquals(5000, $result['data']['balanceAmount']);
        $this->assertEquals($result, $driver->getCredit());
    }

    /** @test */
    public function requests_send_case_sensitive_api_key_and_json_headers(): void
    {
        $driver = $this->makeDriver([$this->successSendResponse()]);
        $driver->sendNormal('09120000000', 'header check');

        $request = $this->lastRequest();

        $headerNames = array_keys($request->getHeaders());
        $this->assertContains('Api-Key', $headerNames);
        $this->assertEquals('test-faraz-key', $request->getHeaderLine('Api-Key'));
        $this->assertEquals('application/json', $request->getHeaderLine('Content-Type'));
        $this->assertEquals('application/json', $request->getHeaderLine('Accept'));
        $this->assertFalse($request->hasHeader('Authorization'));
    }

    /** @test */
    public function send_normal_returns_failure_on_api_error_status(): void
    {
        $driver = $this->makeDriver([
            new Response(200, ['Content-Type' => 'application/json'], json_encode([
                'status'  => 'error',
                'message' => 'Invalid line number',
                'data'    => null,
            ])),
        ]);

        $response = $driver->sendNormal('09120000000', 'پیام');

        $this->assertFalse($response->isSuccessful());
        $this->assertEquals('Invalid line number', $response->message);
    }

    /** @test */
    public function send_pattern_returns_failure_on_http_error(): void
    {
        $driver = $this->makeDriver([
            new Response(401, ['Content-Type' => 'application/json'], json_encode([
                'status'  => 'error',
                'data'    => null,
                'message' => 'Unauthorized',
            ])),
        ]);

        $response = $driver->sendPattern('09120000000', 'pattern_code', ['code' => '12345']);

        $this->assertFalse($response->isSuccessful());
        $this->assertEquals('Unauthorized', $response->message);
    }

    /** @test */
    public function send_normal_returns_failure_on_network_error(): void
    {
        $driver = $this->makeDriver([
            new ConnectException('Connection refused', new Request('POST', 'https://api.iranpayamak.com/ws/v1/sms/simple')),
        ]);

        $response = $driver->sendNormal('09120000000', 'پیام');

        $this->assertFalse($response->isSuccessful());
        $this->assertEquals('Connection refused', $response->message);
    }

    /** @test */
    public function credit_returns_error_payload_on_http_failure(): void
    {
        $driver = $this->makeDriver([
            new Response(401, ['Content-Type' => 'application/json'], json_encode([
                'status'  => 'error',
                'data'    => null,
                'message' => 'Unauthorized',
            ])),
        ]);

        $result = $driver->credit();

        $this->assertEquals('Unauthorized', $result['error']);
    }

    /** @test */
    public function manager_resolves_farazsms_driver(): void
    {
        $manager = new NotifyManager([
            'default' => 'farazsms',
            'log'     => ['enabled' => false],
            'drivers' => [
                'farazsms' => [
                    'api_key'  => 'manager-key',
                    'sender'   => '3000505',
                    'base_url' => 'https://api.iranpayamak.com',
                ],
            ],
        ]);

        $driver = $manager->driver('farazsms');

        $this->assertInstanceOf(FarazSms::class, $driver);
        $this->assertEquals('farazsms', $driver->getName());
        $this->assertEquals('3000505', $driver->getSender());
        $this->assertContains('farazsms', $manager->getAvailableDrivers());
        $this->assertSame($driver, $manager->driver('farazsms'));
    }
}
