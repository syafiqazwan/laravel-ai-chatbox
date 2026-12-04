<?php
namespace DeveloperUnijaya\AiChatbox\Tests\Feature;

use DeveloperUnijaya\AiChatbox\Models\RagChunk;
use DeveloperUnijaya\AiChatbox\Models\RagDocument;
use DeveloperUnijaya\AiChatbox\Orchestration\Tools\KnowledgeBaseSearchTool;
use DeveloperUnijaya\AiChatbox\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;

class KnowledgeBaseSearchToolTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->forbidHttp();

        $doc = RagDocument::create([
            'title' => 'Doc',
            'original_filename' => 'doc.txt',
            'file_type' => 'txt',
            'status' => 'ready',
            'chunk_count' => 1,
            'content' => 'Refunds are processed within five days.',
        ]);
        RagChunk::create([
            'document_id' => $doc->id,
            'chunk_index' => 0,
            'content' => 'Refunds are processed within five days.',
        ]);
    }

    public function test_returns_passages_when_rag_enabled(): void
    {
        config(['ai-chatbox.rag_enabled' => true]);

        $result = app(KnowledgeBaseSearchTool::class)->handle(['query' => 'refunds']);

        $this->assertSame(1, $result['match_count']);
        $this->assertSame(['Refunds are processed within five days.'], $result['passages']);
    }

    public function test_returns_no_passages_when_rag_disabled(): void
    {
        config(['ai-chatbox.rag_enabled' => false]);

        $result = app(KnowledgeBaseSearchTool::class)->handle(['query' => 'refunds']);

        $this->assertSame(0, $result['match_count']);
        $this->assertSame([], $result['passages']);
    }
}
