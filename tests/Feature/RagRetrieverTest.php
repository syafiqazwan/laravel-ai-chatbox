<?php
namespace DeveloperUnijaya\AiChatbox\Tests\Feature;

use DeveloperUnijaya\AiChatbox\Models\RagChunk;
use DeveloperUnijaya\AiChatbox\Models\RagDocument;
use DeveloperUnijaya\AiChatbox\Services\RagRetriever;
use DeveloperUnijaya\AiChatbox\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

class RagRetrieverTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->forbidHttp();
    }

    private function chunk(string $content, ?RagDocument $doc = null): RagChunk
    {
        $doc ??= RagDocument::create([
            'title' => 'Doc',
            'original_filename' => 'doc.txt',
            'file_type' => 'txt',
            'status' => 'ready',
            'chunk_count' => 1,
            'content' => $content,
        ]);

        return RagChunk::create([
            'document_id' => $doc->id,
            'chunk_index' => $doc->chunks()->count(),
            'content' => $content,
        ]);
    }

    public function test_ranks_chunks_by_keyword_hit_count(): void
    {
        $this->chunk('refund window');
        $this->chunk('refund refund policy');

        $this->assertSame(
            ['refund refund policy', 'refund window'],
            (new RagRetriever())->retrieve('refund', 10)
        );
    }

    public function test_chunk_matching_more_distinct_terms_ranks_first(): void
    {
        $this->chunk('refund refund refund refund');
        $this->chunk('refund policy window');

        $this->assertSame(
            ['refund policy window', 'refund refund refund refund'],
            (new RagRetriever())->retrieve('refund policy window', 10)
        );
    }

    public function test_returns_top_k_across_multiple_pages(): void
    {
        // 1200 matching chunks (> one 500-row page); the best ones sit late.
        $doc = RagDocument::create([
            'title' => 'Big', 'original_filename' => 'b.txt', 'file_type' => 'txt',
            'status' => 'ready', 'chunk_count' => 1200, 'content' => 'x',
        ]);
        $rows = [];
        for ($i = 0; $i < 1200; $i++) {
            $hits = match ($i) {
                1100 => 9, 1150 => 7, 1190 => 5,
                default => 1 + ($i % 3),
            };
            $rows[] = [
                'document_id' => $doc->id,
                'chunk_index' => $i,
                'content' => 'c' . $i . str_repeat(' refund', $hits),
                'created_at' => now(), 'updated_at' => now(),
            ];
        }
        foreach (array_chunk($rows, 200) as $part) {
            RagChunk::insert($part);
        }

        $result = (new RagRetriever())->retrieve('refund', 3);

        $this->assertSame(3, count($result));
        $this->assertStringStartsWith('c1100 ', $result[0]);
        $this->assertStringStartsWith('c1150 ', $result[1]);
        $this->assertStringStartsWith('c1190 ', $result[2]);
    }

    public function test_respects_top_k(): void
    {
        foreach (['refund one', 'refund two', 'refund three'] as $content) {
            $this->chunk($content);
        }

        $this->assertCount(2, (new RagRetriever())->retrieve('refund', 2));
    }

    public function test_matching_is_case_insensitive(): void
    {
        $this->chunk('Refund Policy');

        $this->assertSame(['Refund Policy'], (new RagRetriever())->retrieve('REFUND', 10));
    }

    public function test_stop_word_only_query_returns_nothing(): void
    {
        $this->chunk('How are you doing today');

        $this->assertSame([], (new RagRetriever())->retrieve('how are you?', 10));
    }

    public function test_like_wildcards_in_query_do_not_match_everything(): void
    {
        $this->chunk('refund policy');
        $this->chunk('shipping window');

        $this->assertSame([], (new RagRetriever())->retrieve('%%% ___', 10));
    }

    public function test_skips_documents_with_zero_chunk_count(): void
    {
        $doc = RagDocument::create([
            'title' => 'Processing',
            'original_filename' => 'p.txt',
            'file_type' => 'txt',
            'status' => 'processing',
            'chunk_count' => 0,
            'content' => 'refund policy',
        ]);
        $this->chunk('refund policy', $doc);

        $this->assertSame([], (new RagRetriever())->retrieve('refund', 10));
    }

    public function test_document_scope_excludes_other_documents(): void
    {
        $a = $this->chunk('refund from A')->document;
        $this->chunk('refund from B');

        $this->assertSame(
            ['refund from A'],
            (new RagRetriever())->retrieve('refund', 10, $a->id)
        );
    }
}
