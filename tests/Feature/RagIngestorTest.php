<?php
namespace DeveloperUnijaya\AiChatbox\Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use DeveloperUnijaya\AiChatbox\Models\RagChunk;
use DeveloperUnijaya\AiChatbox\Models\RagDocument;
use DeveloperUnijaya\AiChatbox\Services\RagIngestor;
use DeveloperUnijaya\AiChatbox\Tests\TestCase;

class RagIngestorTest extends TestCase
{
    use RefreshDatabase;

    /** @param array<string,mixed> $overrides */
    private function cfg(array $overrides = []): array
    {
        return array_merge([
            'rag_chunk_size' => 500,
            'rag_chunk_overlap' => 50,
        ], $overrides);
    }

    private function doc(string $content = 'Some content.'): RagDocument
    {
        return RagDocument::create([
            'title' => 'Doc',
            'original_filename' => 'doc.txt',
            'file_type' => 'txt',
            'status' => 'processing',
            'chunk_count' => 0,
            'content' => $content,
        ]);
    }

    public function test_reingest_replaces_previous_chunks_atomically(): void
    {
        $doc = $this->doc('First version.');

        // Seed a stale chunk from a "previous" ingest.
        RagChunk::create(['document_id' => $doc->id, 'chunk_index' => 0, 'content' => 'STALE', 'embedding' => null]);

        (new RagIngestor())->ingest($doc, 'Fresh content one. Fresh content two.', $this->cfg());

        $doc->refresh();
        $this->assertSame('ready', $doc->status);
        // Old chunk is gone; new set is present and counted.
        $this->assertSame(0, RagChunk::where('document_id', $doc->id)->where('content', 'STALE')->count());
        $this->assertSame($doc->chunk_count, RagChunk::where('document_id', $doc->id)->count());
        $this->assertGreaterThan(0, $doc->chunk_count);
    }

    public function test_empty_content_is_ready_with_zero_chunks(): void
    {
        $doc = $this->doc('');
        (new RagIngestor())->ingest($doc, '', $this->cfg());
        $doc->refresh();
        $this->assertSame('ready', $doc->status);
        $this->assertSame(0, $doc->chunk_count);
        $this->assertNull($doc->error_message);
    }

    public function test_ingest_makes_no_http_calls_even_with_legacy_embedding_config(): void
    {
        $this->forbidHttp();
        $doc = $this->doc('Refunds are processed within five days.');
        (new RagIngestor())->ingest($doc, $doc->content, $this->cfg([
            'rag_embedding_url' => 'http://embed.example.com/v1/embeddings',
            'rag_embedding_model' => 'legacy-model',
        ]));
        $doc->refresh();
        $this->assertSame('ready', $doc->status);
        $this->assertGreaterThan(0, $doc->chunk_count);
    }

    public function test_max_chunks_per_document_caps_ingestion(): void
    {
        // Ten long, delimiter-less paragraphs at a tiny chunk size produce well
        // over the cap of 3; only the first 3 chunks should be stored.
        $paras = [];
        for ($i = 0; $i < 10; $i++) {
            $paras[] = trim(str_repeat("word{$i} ", 20));
        }
        $content = implode("\n\n", $paras);

        $doc = $this->doc();
        (new RagIngestor())->ingest($doc, $content, $this->cfg([
            'rag_chunk_size' => 25,
            'rag_chunk_overlap' => 0,
            'rag_max_chunks_per_document' => 3,
        ]));

        $doc->refresh();
        $this->assertSame('ready', $doc->status);
        $this->assertSame(3, $doc->chunk_count);
        $this->assertSame(3, RagChunk::where('document_id', $doc->id)->count());
        $this->assertStringContainsString('exceeded rag_max_chunks_per_document', $doc->error_message);
    }

    public function test_stores_content_hash_after_ingest(): void
    {
        $doc = $this->doc('Hash me.');
        (new RagIngestor())->ingest($doc, 'Hash me.', $this->cfg());

        $this->assertSame(hash('sha256', 'Hash me.'), $doc->fresh()->content_hash);
    }
}
