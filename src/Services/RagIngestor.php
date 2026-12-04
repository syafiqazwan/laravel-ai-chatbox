<?php
namespace DeveloperUnijaya\AiChatbox\Services;

use DeveloperUnijaya\AiChatbox\Models\RagChunk;
use DeveloperUnijaya\AiChatbox\Models\RagDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Chunks a document's content and persists the chunks (keyword search only),
 * then updates the document's status/chunk_count.
 *
 * Extracted from RagController so both the upload flow and the
 * `ai-chatbox:graphify` import command share one ingestion code path.
 */
class RagIngestor
{
    /**
     * @param  array  $cfg  Resolved active-provider config (AiManager::resolveConfig()).
     */
    public function ingest(RagDocument $document, string $content, array $cfg): void
    {
        // Lift PHP's execution time limit for this admin-only operation.
        set_time_limit((int) config('ai-chatbox.rag_processing_timeout', 0));

        $chunker = new DocumentChunker();
        $chunkSize = (int) ($cfg['rag_chunk_size'] ?? 500);
        $overlap = (int) ($cfg['rag_chunk_overlap'] ?? 50);

        $textChunks = $chunker->chunk($content, $chunkSize, $overlap);

        // Bound the number of chunks so one oversized upload can't spawn tens of
        // thousands of chunks and exhaust workers.
        $maxChunks = max(0, (int) ($cfg['rag_max_chunks_per_document'] ?? 5000));
        $errorMessage = null;
        if ($maxChunks > 0 && count($textChunks) > $maxChunks) {
            Log::warning('AI Chatbox RAG: document exceeded rag_max_chunks_per_document — truncating.', [
                'document_id' => $document->id,
                'produced' => count($textChunks),
                'cap' => $maxChunks,
            ]);
            $textChunks = array_slice($textChunks, 0, $maxChunks);
            $errorMessage = "Only the first {$maxChunks} chunks were indexed (document exceeded rag_max_chunks_per_document).";
        }

        $now = now();
        $rows = [];
        foreach ($textChunks as $index => $chunkText) {
            $rows[] = [
                'document_id' => $document->id,
                'chunk_index' => $index,
                'content' => $chunkText,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }

        $count = count($rows);
        $contentHash = hash('sha256', $content);

        // Swap the chunks and update the document atomically, so retrieval never
        // sees a half-replaced set and any failure rolls back cleanly (leaving
        // the old chunks in place). Rows are batch-inserted rather than one
        // query per chunk.
        DB::transaction(function () use ($document, $rows, $count, $errorMessage, $contentHash) {
            $document->chunks()->delete();

            foreach (array_chunk($rows, 500) as $batch) {
                RagChunk::insert($batch);
            }

            $document->update([
                'status' => 'ready',
                'chunk_count' => $count,
                'error_message' => $errorMessage,
                // Records the ingested content so callers (e.g. the graphify
                // importer) can skip re-importing an unchanged document.
                'content_hash' => $contentHash,
            ]);
        });
    }
}
