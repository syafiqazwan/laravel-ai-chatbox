<?php
namespace DeveloperUnijaya\AiChatbox\Tests\Feature;

use DeveloperUnijaya\AiChatbox\Tests\TestCase;

/**
 * The admin config viewer must never render secret values (API tokens, keys)
 * in cleartext — previously only `api_token` was masked, leaking
 * any other secret key.
 */
class AdminConfigMaskingTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(); // Bypass [web, auth] on the admin route
    }

    public function test_api_token_is_still_masked_in_the_config_viewer(): void
    {
        $this->app['config']->set('ai-chatbox.providers.testprovider.api_token', 'sk-topsecret-wxyz9876');

        $this->get('/ai-chatbox/admin')
            ->assertOk()
            ->assertDontSee('sk-topsecret-wxyz9876', false)
            ->assertDontSee('sk-topsecret', false);
    }

    public function test_non_secret_token_key_is_not_masked(): void
    {
        // `max_tokens` ends in "tokens" (plural) and must NOT be treated as a secret.
        $this->app['config']->set('ai-chatbox.max_tokens', 4096);

        $this->get('/ai-chatbox/admin')
            ->assertOk()
            ->assertSee('4096', false);
    }
}
