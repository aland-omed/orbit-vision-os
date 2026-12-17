<?php

declare(strict_types=1);

namespace App\Modules\Creative\Domain;

/**
 * The text of each concept in a `concept` artifact that is embedded and compared: title, big idea and
 * hook, exactly as the artifact stores them. Taken from the stored artifact, never from the caller,
 * so a score always describes what the owner will see.
 */
final class ConceptText
{
    public const MAX = 5;

    /**
     * @param  array<string, mixed>  $content
     * @return list<array{id: string, title: string, text: string}>
     */
    public static function from(array $content): array
    {
        $concepts = $content['concepts'] ?? null;
        if (! is_array($concepts) || ! array_is_list($concepts)) {
            return [];
        }
        $out = [];
        foreach (array_slice($concepts, 0, self::MAX) as $i => $concept) {
            if (! is_array($concept)) {
                continue;
            }
            $title = is_string($concept['title'] ?? null) ? trim($concept['title']) : '';
            $idea = is_string($concept['big_idea'] ?? null) ? trim($concept['big_idea']) : '';
            $hook = is_string($concept['hook'] ?? null) ? trim($concept['hook']) : '';
            $text = mb_substr(trim("{$title}\n{$idea}\n{$hook}"), 0, 4000);
            if ($text === '') {
                continue;
            }
            $id = is_string($concept['id'] ?? null) && $concept['id'] !== '' ? mb_substr($concept['id'], 0, 40) : 'c'.($i + 1);
            $out[] = ['id' => $id, 'title' => mb_substr($title !== '' ? $title : $id, 0, 200), 'text' => $text];
        }

        return $out;
    }
}
