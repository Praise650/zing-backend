<?php

namespace App\Services\Generation;

use App\Enums\GenerationError;
use Illuminate\Support\Str;

/** Model output is untrusted: keep what is well formed, drop the rest. */
class StudySetParser
{
    /**
     * @return array<string, mixed> Shaped like the app's GeneratedContent
     *
     * @throws GenerationFailed when there is no usable summary
     */
    public function parse(string $content): array
    {
        $json = preg_replace('/^\s*```(?:json)?|```\s*$/', '', $content);
        $data = json_decode((string) $json, true);

        if (! is_array($data) || ($summary = $this->text($data['summaryText'] ?? null)) === null) {
            throw new GenerationFailed(GenerationError::InvalidOutput);
        }

        return [
            'title' => $this->text($data['title'] ?? null),
            'summaryText' => $summary,
            'keyConcepts' => $this->texts($data['keyConcepts'] ?? null),
            'takeaways' => $this->texts($data['takeaways'] ?? null),
            'flashcards' => $this->items($data['flashcards'] ?? null, $this->flashcard(...)),
            'questions' => $this->items($data['questions'] ?? null, $this->question(...)),
        ];
    }

    private function text(mixed $value): ?string
    {
        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /** @return list<string> */
    private function texts(mixed $value): array
    {
        return $this->items($value, $this->text(...));
    }

    private function items(mixed $value, callable $map): array
    {
        if (! is_array($value)) {
            return [];
        }

        return array_values(array_filter(array_map($map, $value), fn ($item) => $item !== null));
    }

    private function flashcard(mixed $card): ?array
    {
        $question = $this->text($card['question'] ?? null);
        $answer = $this->text($card['answer'] ?? null);

        if ($question === null || $answer === null) {
            return null;
        }

        return [
            'id' => (string) Str::uuid(),
            'question' => $question,
            'answer' => $answer,
            'explanation' => $this->text($card['explanation'] ?? null),
        ];
    }

    private function question(mixed $item): ?array
    {
        $question = $this->text($item['question'] ?? null);
        $options = $item['options'] ?? null;
        $correct = $item['correctOptionIndex'] ?? null;

        // A dropped option would shift the answer, so one bad option drops the question.
        if ($question === null || ! is_array($options) || ! array_is_list($options)
            || count($options) < 2 || count($this->texts($options)) !== count($options)
            || ! is_int($correct) || $correct < 0 || $correct >= count($options)) {
            return null;
        }

        return [
            'id' => (string) Str::uuid(),
            'question' => $question,
            'options' => $this->texts($options),
            'correctOptionIndex' => $correct,
            'explanation' => $this->text($item['explanation'] ?? null) ?? '',
        ];
    }
}
