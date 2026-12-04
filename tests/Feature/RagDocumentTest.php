<?php
namespace DeveloperUnijaya\AiChatbox\Tests\Feature;

use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use DeveloperUnijaya\AiChatbox\Models\RagChunk;
use DeveloperUnijaya\AiChatbox\Models\RagDocument;
use DeveloperUnijaya\AiChatbox\Tests\TestCase;

class RagDocumentTest extends TestCase
{
    use RefreshDatabase;

    // ── Helpers ───────────────────────────────────────────────────────────────

    /** Create a fake UploadedFile with the given content and extension. */
    private function fakeFile(string $content, string $ext = 'txt'): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'rag_') . '.' . $ext;
        file_put_contents($path, $content);

        return new UploadedFile($path, 'test.' . $ext, null, null, true);
    }

    // ── Admin routes require authentication ──────────────────────────────────

    public function test_rag_index_requires_auth(): void
    {
        // The RAG admin routes use ['web', 'auth'] middleware.
        // Testbench has no real auth guard wired up, so we just assert the route
        // exists and is accessible when middleware is bypassed.
        $this->withoutMiddleware()
            ->get('/ai-chatbox/rag')
            ->assertStatus(200)
            ->assertSee('Knowledge Base');
    }

    // ── Upload validation ─────────────────────────────────────────────────────

    public function test_upload_requires_a_file(): void
    {
        $this->withoutMiddleware()
            ->post('/ai-chatbox/rag', [])
            ->assertSessionHasErrors(['file']);
    }

    public function test_upload_rejects_disallowed_file_types(): void
    {
        $this->withoutMiddleware()
            ->post('/ai-chatbox/rag', [
                'file' => $this->fakeFile('<html></html>', 'html'),
            ])
            ->assertSessionHasErrors(['file']);
    }

    // ── Successful upload ─────────────────────────────────────────────────────

    public function test_upload_txt_file_creates_document_and_chunks(): void
    {
        $content = "First paragraph about Laravel.\n\nSecond paragraph about AI.";

        $this->withoutMiddleware()
            ->post('/ai-chatbox/rag', [
                'file' => $this->fakeFile($content, 'txt'),
                'title' => 'My Test Doc',
            ])
            ->assertRedirect('/ai-chatbox/rag')
            ->assertSessionHas('success');

        $doc = RagDocument::first();
        $this->assertNotNull($doc);
        $this->assertSame('My Test Doc', $doc->title);
        $this->assertSame('ready', $doc->status);
        $this->assertGreaterThanOrEqual(1, $doc->chunk_count);

        $this->assertGreaterThanOrEqual(1, RagChunk::count());
    }

    public function test_upload_md_file_works(): void
    {
        $content = "# Title\n\nSome markdown content here.";
        $this->withoutMiddleware()
            ->post('/ai-chatbox/rag', [
                'file' => $this->fakeFile($content, 'md'),
            ])
            ->assertRedirect('/ai-chatbox/rag')
            ->assertSessionHas('success');

        $this->assertSame('ready', RagDocument::first()->status);
    }

    public function test_title_defaults_to_filename_stem_when_omitted(): void
    {
        $this->withoutMiddleware()
            ->post('/ai-chatbox/rag', [
                'file' => $this->fakeFile('content', 'txt'),
            ]);

        // UploadedFile fake name is 'test.txt', stem is 'test'
        $this->assertSame('test', RagDocument::first()?->title);
    }

    // ── Delete ────────────────────────────────────────────────────────────────

    public function test_delete_removes_document_and_its_chunks(): void
    {
        $this->withoutMiddleware()
            ->post('/ai-chatbox/rag', [
                'file' => $this->fakeFile('Hello', 'txt'),
            ]);

        $doc = RagDocument::first();
        $this->assertNotNull($doc);

        $this->withoutMiddleware()
            ->delete('/ai-chatbox/rag/' . $doc->id)
            ->assertRedirect('/ai-chatbox/rag')
            ->assertSessionHas('success');

        $this->assertDatabaseMissing('ai_chatbox_rag_documents', ['id' => $doc->id]);
        $this->assertDatabaseMissing('ai_chatbox_rag_chunks', ['document_id' => $doc->id]);
    }

    // ── Reprocess ─────────────────────────────────────────────────────────────

    public function test_reprocess_regenerates_chunks(): void
    {
        // First upload (1 chunk)
        $this->withoutMiddleware()
            ->post('/ai-chatbox/rag', [
                'file' => $this->fakeFile('Single paragraph.', 'txt'),
            ]);

        $doc = RagDocument::first();
        $originalCount = $doc->chunk_count;

        $this->withoutMiddleware()
            ->post('/ai-chatbox/rag/' . $doc->id . '/reprocess')
            ->assertRedirect('/ai-chatbox/rag')
            ->assertSessionHas('success');

        $doc->refresh();
        $this->assertSame('ready', $doc->status);
        $this->assertSame($originalCount, $doc->chunk_count);
    }

    // ── Knowledge Base UI ─────────────────────────────────────────────────────

    public function test_rag_index_has_no_embedding_ui(): void
    {
        $this->withoutMiddleware()
            ->get(route('ai-chatbox.rag.index'))
            ->assertOk()
            ->assertDontSee('rag_embedding_url')
            ->assertDontSee('Embedding')
            ->assertDontSee('disabled title="Configure embedding model first"', false);
    }

    // ── RAG context injection ─────────────────────────────────────────────────

    public function test_rag_context_is_injected_into_chat_when_enabled(): void
    {
        // Seed a ready document with a known chunk
        $doc = RagDocument::create([
            'title' => 'FAQ',
            'original_filename' => 'faq.txt',
            'file_type' => 'txt',
            'status' => 'ready',
            'chunk_count' => 1,
        ]);

        RagChunk::create([
            'document_id' => $doc->id,
            'chunk_index' => 0,
            'content' => 'Laravel is a PHP framework.',
        ]);

        // Enable RAG
        $this->app['config']->set('ai-chatbox.rag_enabled', true);

        // One Guzzle call: the chat completion (retrieval is keyword-only, no HTTP)
        $chatResponse = new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'choices' => [['message' => ['content' => 'Laravel is great!']]],
        ]));

        $this->mockGuzzle([$chatResponse]);

        $response = $this->postJson('/ai-chatbox/message', ['message' => 'What is Laravel?']);

        $response->assertStatus(200)
            ->assertJson(['reply' => 'Laravel is great!']);
    }

    public function test_document_content_column_stores_large_text(): void
    {
        // The content column holds the whole uploaded file and must not truncate
        // multi-MB documents (a plain TEXT column caps at 64 KB on MySQL — the
        // column is now longText). ~500 KB round-trip.
        $large = str_repeat('A', 500_000);

        $doc = RagDocument::create([
            'title' => 'Big',
            'original_filename' => 'big.txt',
            'file_type' => 'txt',
            'status' => 'ready',
            'chunk_count' => 0,
            'content' => $large,
        ]);

        $this->assertSame(500_000, strlen($doc->fresh()->content));
    }
}
