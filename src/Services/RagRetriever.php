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
     * remaining term, ranked by number of distinct terms matched, then total term hits,
     * best match first. Ties break on document_id then chunk_index so results are deterministic.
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

        $limit = max(1, $topK);
        $best = [];

        // Stream candidates page by page and keep only a bounded top-K buffer,
        // so memory stays flat regardless of how many chunks match.
        $candidates = RagChunk::whereHas('document', fn($q) => $q->where('chunk_count', '>', 0))
            ->when($documentId !== null, fn($q) => $q->where('document_id', $documentId))
            ->where(function ($q) use ($terms) {
                foreach ($terms as $term) {
                    $q->orWhereRaw('LOWER(content) LIKE ?', ['%' . $term . '%']);
                }
            })
            ->select(['id', 'document_id', 'chunk_index', 'content'])
            ->toBase()
            ->lazyById(500, 'id');

        $compare = fn($a, $b) => [$b['distinct'], $b['hits'], $a['document_id'], $a['chunk_index']]
            <=> [$a['distinct'], $a['hits'], $b['document_id'], $b['chunk_index']];

        foreach ($candidates as $row) {
            $lower = mb_strtolower($row->content);
            $distinct = 0;
            $hits = 0;
            foreach ($terms as $term) {
                $count = substr_count($lower, $term);
                if ($count > 0) {
                    $distinct++;
                    $hits += $count;
                }
            }

            $best[] = [
                'content' => $row->content,
                'document_id' => $row->document_id,
                'chunk_index' => $row->chunk_index,
                'distinct' => $distinct,
                'hits' => $hits,
            ];

            if (count($best) >= $limit * 2 + 50) {
                usort($best, $compare);
                $best = array_slice($best, 0, $limit);
            }
        }

        usort($best, $compare);

        return array_values(array_map(
            fn($c) => $c['content'],
            array_slice($best, 0, $limit)
        ));
    }
}
