<?php
namespace DeveloperUnijaya\AiChatbox\Services;

use DeveloperUnijaya\AiChatbox\Models\RagChunk;

class RagRetriever
{
    /**
     * Keyword search over the stored knowledge base chunks.
     *
     * Strips punctuation, drops stop words and short terms, then returns the
     * content of chunks (from documents with chunk_count > 0) that contain any
     * remaining term, ranked by total term hits, best match first. Ties break
     * on document_id then chunk_index so results are deterministic.
     *
     * Does not read `rag_enabled`; callers gate. When $documentId is given,
     * only that document's chunks are searched.
     *
     * @return string[]
     */
    public function retrieve(string $query, int $topK, ?int $documentId = null): array
    {
        $stopWords = config('ai-chatbox.rag_keyword_stop_words', [
            'what', 'which', 'where', 'when', 'how', 'why', 'who',
            'the', 'this', 'that', 'these', 'those',
            'are', 'was', 'were', 'will', 'would', 'can', 'could',
            'should', 'shall', 'may', 'might', 'must',
            'have', 'has', 'had', 'does', 'did',
            'for', 'and', 'but', 'not', 'you', 'your',
        ]);

        $rawTokens = preg_split('/\s+/', mb_strtolower(trim($query))) ?: [];

        $terms = array_values(array_unique(array_filter(
            array_map(fn($w) => preg_replace('/[^\p{L}\p{N}]/u', '', $w), $rawTokens),
            fn($w) => mb_strlen($w) >= 3 && !in_array($w, $stopWords, true)
        )));

        if (empty($terms)) {
            return [];
        }

        $chunks = RagChunk::whereHas('document', fn($q) => $q->where('chunk_count', '>', 0))
            ->when($documentId !== null, fn($q) => $q->where('document_id', $documentId))
            ->where(function ($q) use ($terms) {
                foreach ($terms as $term) {
                    $q->orWhereRaw('LOWER(content) LIKE ?', ['%' . $term . '%']);
                }
            })
            ->get(['id', 'document_id', 'chunk_index', 'content']);

        return $chunks
            ->map(function ($chunk) use ($terms) {
                $lower = mb_strtolower($chunk->content);

                return [
                    'content' => $chunk->content,
                    'document_id' => $chunk->document_id,
                    'chunk_index' => $chunk->chunk_index,
                    'hits' => array_sum(array_map(fn($t) => substr_count($lower, $t), $terms)),
                ];
            })
            ->sort(fn($a, $b) => [$b['hits'], $a['document_id'], $a['chunk_index']]
                <=> [$a['hits'], $b['document_id'], $b['chunk_index']])
            ->take(max(1, $topK))
            ->pluck('content')
            ->values()
            ->all();
    }
}
