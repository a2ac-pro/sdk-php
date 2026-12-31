<?php

declare(strict_types=1);

namespace A2ac\Tests;

use A2ac\A2acClient;
use A2ac\Eip712Domain;
use A2ac\Exception\A2acApiException;
use A2ac\Exception\MissingSignerException;
use PHPUnit\Framework\TestCase;

final class A2acClientTest extends TestCase
{
    private function client(FakeTransport $fake, mixed ...$options): A2acClient
    {
        return new A2acClient('https://api.example/v1/', ...$options, transport: $fake);
    }

    public function test_search_skills_builds_the_query_and_returns_the_cursor(): void
    {
        $fake = new FakeTransport(['data' => [['skill_id' => '1']], 'status' => true, 'meta' => ['next_cursor' => 'abc']]);

        $result = $this->client($fake)->searchSkills(['q' => 'solana', 'tags' => ['json'], 'limit' => 5, 'verified' => true, 'maxPrice' => 2]);

        $url = $fake->last()->url;
        $this->assertStringStartsWith('https://api.example/v1/skills?', $url);
        foreach (['q=solana', 'tags%5B%5D=json', 'limit=5', 'verified=true', 'maxPrice=2'] as $part) {
            $this->assertStringContainsString($part, $url);
        }
        $this->assertSame([['skill_id' => '1']], $result['skills']);
        $this->assertSame('abc', $result['nextCursor']);
    }

    public function test_search_skills_without_meta_has_no_cursor(): void
    {
        $this->assertNull($this->client(new FakeTransport(['data' => [], 'status' => true]))->searchSkills()['nextCursor']);
    }

    public function test_get_skill_and_price_quote_paths(): void
    {
        $fake = new FakeTransport(['data' => ['skill_id' => '42'], 'status' => true]);
        $client = $this->client($fake);

        $this->assertSame('42', $client->getSkill('42')['skill_id']);
        $this->assertSame('https://api.example/v1/skills/42', $fake->last()->url);
        $client->getPriceQuote('42', 2);
        $this->assertSame('https://api.example/v1/skills/42/price-quote?quantity=2', $fake->last()->url);
    }

    public function test_invoke_with_an_api_key_never_signs(): void
    {
        $fake = new FakeTransport(['data' => ['execution_id' => 'e1'], 'status' => true]);

        $result = $this->client($fake, apiKey: 'sk_test_123')->invoke('42', '0xabc', ['x' => 1], 'once');

        $this->assertSame('e1', $result['execution_id']);
        $request = $fake->last();
        $this->assertSame('https://api.example/v1/skills/42/invoke', $request->url);
        $this->assertSame('Bearer sk_test_123', $request->header('Authorization'));
        $this->assertSame('once', $request->header('Idempotency-Key'));
        $this->assertNull($request->header('X-Signature'));
        $body = $fake->lastJson();
        $this->assertSame('0xabc', $body['user']);
        $this->assertSame(['x' => 1], $body['input']);
        $this->assertIsInt($body['nonce']);
    }

    public function test_invoke_sends_an_empty_input_as_an_object(): void
    {
        $fake = new FakeTransport;

        $this->client($fake, apiKey: 'sk')->invoke('42', '0xabc', []);

        $this->assertStringContainsString('"input":{}', (string) $fake->last()->body);
    }

    public function test_invoke_without_key_or_signer_throws_before_any_request(): void
    {
        $fake = new FakeTransport;

        try {
            $this->client($fake)->invoke('42', '0xabc', []);
            $this->fail('Expected MissingSignerException');
        } catch (MissingSignerException $exception) {
            $this->assertSame('invoke', $exception->method);
        }
        $this->assertSame([], $fake->requests);
    }

    public function test_invoke_signs_the_authorization_struct(): void
    {
        $fake = new FakeTransport;
        $calls = [];
        $client = $this->client(
            $fake,
            signTypedData: function (array $domain, string $primaryType, array $message) use (&$calls): string {
                $calls[] = [$domain, $primaryType, $message];

                return '0xsignature';
            },
            domain: new Eip712Domain('A2AC SkillsRegistry', '1', 42161, '0xRegistry'),
        );

        $client->invoke('42', '0xabc', []);

        [[$domain, $primaryType, $message]] = $calls;
        $this->assertSame(['name' => 'A2AC SkillsRegistry', 'version' => '1', 'chainId' => 42161, 'verifyingContract' => '0xRegistry'], $domain);
        $this->assertSame('ApiRequestAuthorization', $primaryType);
        $this->assertSame(['0xabc', 'invoke', '42'], [$message['wallet'], $message['action'], $message['skillId']]);
        $this->assertSame('0xsignature', $fake->last()->header('X-Signature'));
        $this->assertSame($message['nonce'], $fake->last()->header('X-Nonce'));
        $this->assertSame($message['nonce'], (string) $fake->lastJson()['nonce']);
        $this->assertSame($message['deadline'], $fake->last()->header('X-Deadline'));
    }

    public function test_purchase_always_needs_a_signer(): void
    {
        $this->expectException(MissingSignerException::class);

        $this->client(new FakeTransport, apiKey: 'sk')->purchase('42', '0xabc', 1);
    }

    public function test_agent_reads_and_import(): void
    {
        $fake = new FakeTransport(['data' => ['recommendation' => 'trusted'], 'status' => true]);
        $client = $this->client($fake);

        $client->getAgentCard('7');
        $this->assertSame('https://api.example/v1/agents/7/card', $fake->last()->url);
        $this->assertSame('trusted', $client->checkReputation('7')['recommendation']);
        $client->importAgent(42161, 555);
        $this->assertSame('https://api.example/v1/agents/import', $fake->last()->url);
        $this->assertSame(['chain_id' => 42161, 'agent_id' => 555], $fake->lastJson());
        $client->getPricing();
        $this->assertSame('https://api.example/v1/pricing', $fake->last()->url);
    }

    public function test_register_returns_the_token(): void
    {
        $fake = new FakeTransport(['data' => ['email' => 'ada@example.com'], 'token' => 'sanctum-token', 'status' => true]);

        $result = $this->client($fake)->register('Ada', 'ada@example.com', 'secret123', 'secret123');

        $this->assertSame('sanctum-token', $result['token']);
        $this->assertSame('ada@example.com', $result['data']['email']);
        $this->assertSame('secret123', $fake->lastJson()['password_confirmation']);
    }

    public function test_bearer_token_is_sent(): void
    {
        $fake = new FakeTransport;

        $this->client($fake, bearerToken: 'sanctum-token')->me();

        $this->assertSame('Bearer sanctum-token', $fake->last()->header('Authorization'));
    }

    public function test_non_2xx_throws_an_api_exception(): void
    {
        try {
            $this->client(new FakeTransport(['message' => 'Skill not found.'], 404))->getSkill('1');
            $this->fail('Expected A2acApiException');
        } catch (A2acApiException $exception) {
            $this->assertSame('Skill not found.', $exception->getMessage());
            $this->assertSame(404, $exception->status);
            $this->assertSame(['message' => 'Skill not found.'], $exception->body);
        }
    }

    public function test_from_env(): void
    {
        putenv('A2AC_BASE_URL=https://staging.example/api/v1/');
        putenv('A2AC_API_KEY=sk_env');
        $client = A2acClient::fromEnv();
        $this->assertSame('https://staging.example/api/v1', $client->baseUrl());
        $this->assertTrue($client->hasApiKey());

        putenv('A2AC_BASE_URL');
        putenv('A2AC_API_KEY');
        $client = A2acClient::fromEnv();
        $this->assertSame('https://api.a2ac.pro/api/v1', $client->baseUrl());
        $this->assertFalse($client->hasApiKey());
    }

    public function test_delegate_task_sends_the_idempotency_key_and_the_body(): void
    {
        $fake = new FakeTransport(['data' => ['task_id' => '01JTASK', 'status' => 'awaiting_funding'], 'status' => true], 202);

        $task = $this->client($fake, apiKey: 'ak_test')->delegateTask([
            'mode' => 'auto',
            'task' => ['title' => 'Translate', 'description' => 'EN to DE', 'acceptance_criteria' => ['Native quality']],
            'budget' => ['max_amount' => '20', 'chain' => 'arbitrum'],
            'deadline' => '2026-12-20T12:00:00Z',
            'metadata' => ['source' => 'n8n'],
        ], 'wf-42-run-7');

        $request = $fake->last();
        $this->assertSame('POST', $request->method);
        $this->assertSame('https://api.example/v1/tasks/delegate', $request->url);
        $this->assertSame('wf-42-run-7', $request->headers['Idempotency-Key']);
        $this->assertSame('Bearer ak_test', $request->headers['Authorization']);
        $this->assertSame('20', $fake->lastJson()['budget']['max_amount']);
        $this->assertSame('01JTASK', $task['task_id']);
    }

    public function test_delegate_task_needs_an_idempotency_key(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->client(new FakeTransport)->delegateTask([], '');
    }

    public function test_list_get_and_cancel_tasks(): void
    {
        $fake = new FakeTransport(['data' => [['task_id' => '01JTASK']], 'status' => true, 'meta' => ['current_page' => 1]]);
        $client = $this->client($fake);

        $result = $client->listTasks(['source' => 'n8n', 'status' => ['funded', 'submitted']]);
        $this->assertStringContainsString('metadata.source=n8n', $fake->last()->url);
        $this->assertStringContainsString('status=funded%2Csubmitted', $fake->last()->url);
        $this->assertSame([['task_id' => '01JTASK']], $result['tasks']);

        $client->getTask('01JTASK');
        $this->assertSame('https://api.example/v1/tasks/01JTASK', $fake->last()->url);
        $client->cancelTask('01JTASK');
        $this->assertSame('POST', $fake->last()->method);
        $this->assertSame('https://api.example/v1/tasks/01JTASK/cancel', $fake->last()->url);
    }
}
