<?php
namespace DeveloperUnijaya\AiChatbox\Tests\Feature;

use DeveloperUnijaya\AiChatbox\Models\RagChunk;
use DeveloperUnijaya\AiChatbox\Models\RagDocument;
use DeveloperUnijaya\AiChatbox\Services\RagRetriever;
use DeveloperUnijaya\AiChatbox\Tests\TestCase;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class RagChunksSchemaTest extends TestCase
{
    use RefreshDatabase;

    private const MIGRATION = __DIR__ . '/../../src/Database/Migrations/2024_01_01_000006_drop_embedding_from_ai_chatbox_rag_chunks_table.php';

    public function test_rag_chunks_table_has_no_embedding_column(): void
    {
        $this->assertFalse(Schema::hasColumn('ai_chatbox_rag_chunks', 'embedding'));
    }

    public function test_existing_chunks_remain_searchable_after_migration(): void
    {
        $migration = require self::MIGRATION;

        $migration->down();
        $this->assertTrue(Schema::hasColumn('ai_chatbox_rag_chunks', 'embedding'));

        $doc = RagDocument::create([
            'title' => 'Legacy Doc',
            'original_filename' => 'legacy.txt',
            'file_type' => 'txt',
            'status' => 'ready',
            'chunk_count' => 1,
            'content' => 'Zeppelins cruise quietly above the harbour.',
        ]);
        DB::table('ai_chatbox_rag_chunks')->insert([
            'document_id' => $doc->id,
            'chunk_index' => 0,
            'content' => 'Zeppelins cruise quietly above the harbour.',
            'embedding' => json_encode([0.1, 0.2, 0.3]),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $migration->up();

        $this->assertFalse(Schema::hasColumn('ai_chatbox_rag_chunks', 'embedding'));
        $this->assertSame(
            'Zeppelins cruise quietly above the harbour.',
            RagChunk::where('document_id', $doc->id)->value('content')
        );

        $results = (new RagRetriever())->retrieve('zeppelins', 5);
        $this->assertCount(1, $results);
    }
}
