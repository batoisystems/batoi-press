<?php
declare(strict_types=1);

namespace Batoi\Press\Application;

/** Reduce markup to a closed vocabulary. No text, identities, script or destinations survive. */
final class HealthMarkup
{
    private array $checks = [];
    private array $types = [];
    private int $pairs = 0;
    private bool $author = false;
    private bool $published = false;
    private bool $modified = false;

    private static function text(mixed $value): bool
    {
        return is_string($value) && trim($value) !== '';
    }

    private static function date(mixed $value): bool
    {
        return is_string($value) && preg_match('/^(\d{4})-(\d\d)-(\d\d)(?:T\d\d:\d\d(?::\d\d(?:\.\d+)?)?(?:Z|[+-]\d\d:\d\d)?)?$/D', $value, $m)
            && checkdate((int)$m[2], (int)$m[3], (int)$m[1]) && strtotime($value) !== false;
    }

    private static function listOf(mixed $value): array
    {
        return is_array($value) ? $value : ($value === null ? [] : [$value]);
    }

    private static function named(mixed $value): bool
    {
        foreach (self::listOf($value) as $person) {
            if (self::text($person) || self::text($person->name ?? null)) return true;
        }
        return false;
    }

    private static function typed(mixed $node, string $type): bool
    {
        foreach (self::listOf($node->{'@type'} ?? null) as $name) {
            if (in_array($name, [$type, 'https://schema.org/' . $type, 'http://schema.org/' . $type], true)) return true;
        }
        return false;
    }

    private function check(object $node, string $type): void
    {
        $missing = [];
        if (in_array($type, ['Article', 'NewsArticle', 'BlogPosting'], true)) {
            if (!self::text($node->headline ?? null)) $missing[] = 'headline';
            if (!self::named($node->author ?? null)) $missing[] = 'author';
            else $this->author = true;
            if (!self::date($node->datePublished ?? null)) $missing[] = 'datePublished';
            else $this->published = true;
            if (isset($node->dateModified) && !self::date($node->dateModified)) $missing[] = 'dateModified';
            if (self::date($node->dateModified ?? null)) $this->modified = true;
        } elseif ($type === 'Organization') {
            if (!self::text($node->name ?? null)) $missing[] = 'name';
            if (!self::text($node->url ?? null) || !preg_match('~^https?://~i', $node->url)
                || !filter_var($node->url, FILTER_VALIDATE_URL)) $missing[] = 'url';
        } elseif ($type === 'FAQPage') {
            $questions = self::listOf($node->mainEntity ?? null);
            if (!$questions) $missing[] = 'mainEntity';
            foreach ($questions as $question) {
                if (!self::typed($question, 'Question') || !self::text($question->name ?? null)) $missing[] = 'question';
                $answer = $question->acceptedAnswer ?? null;
                if (!self::typed($answer, 'Answer') || !self::text($answer->text ?? null)) $missing[] = 'answer';
            }
        } elseif ($type === 'BreadcrumbList') {
            $items = self::listOf($node->itemListElement ?? null);
            if (count($items) < 2) $missing[] = 'itemListElement';
            foreach ($items as $i => $item) {
                if (!self::typed($item, 'ListItem') || ($item->position ?? null) !== $i + 1) $missing[] = 'position';
                if (!self::text($item->name ?? null)) $missing[] = 'name';
                if ($i < count($items) - 1 && !self::text($item->item ?? null) && !self::text($item->item->{'@id'} ?? null)) $missing[] = 'item';
            }
        } else return;
        $row = $this->checks[$type] ?? ['type' => $type, 'evaluated' => 0, 'incomplete' => 0, 'fields' => []];
        ++$row['evaluated'];
        if ($missing) ++$row['incomplete'];
        $row['fields'] = array_values(array_unique(array_merge($row['fields'], $missing)));
        $this->checks[$type] = $row;
    }

    public function visit(mixed $node): void
    {
        if (is_object($node)) {
            if (self::typed($node, 'Question') && self::text($node->name ?? null)
                && self::typed($node->acceptedAnswer ?? null, 'Answer')
                && self::text($node->acceptedAnswer->text ?? null)) ++$this->pairs;
            $seen = [];
            foreach (self::listOf($node->{'@type'} ?? null) as $raw) {
                if (!is_string($raw)) continue;
                $type = preg_replace('~^https?://schema\.org/~', '', $raw);
                if (!preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $type) || isset($seen[$type])) continue;
                $seen[$type] = true;
                if (count($this->types) < 50) $this->types[$type] = true;
                $this->check($node, $type);
            }
        }
        if (is_object($node) || is_array($node)) foreach ($node as $child) $this->visit($child);
    }

    public function facts(\DOMXPath $xpath, int $blocks, int $invalid): array
    {
        foreach ($xpath->query('//meta[@name or @property] | //time[@datetime]') as $tag) {
            $name = strtolower($tag->getAttribute('property') ?: $tag->getAttribute('name') ?: $tag->getAttribute('itemprop'));
            $value = $tag->getAttribute('content') ?: $tag->getAttribute('datetime');
            if (in_array($name, ['author', 'article:author'], true) && self::text($value)) $this->author = true;
            if (in_array($name, ['article:published_time', 'datepublished'], true) && self::date($value)) $this->published = true;
            if (in_array($name, ['article:modified_time', 'datemodified'], true) && self::date($value)) $this->modified = true;
        }
        $details = 0;
        foreach ($xpath->query('//details[summary]') as $detail) {
            $question = trim($xpath->evaluate('string(summary)', $detail));
            if (str_ends_with($question, '?') && trim(str_replace($question, '', $detail->textContent)) !== '') ++$details;
        }
        ksort($this->types);
        return ['json_ld_types' => array_keys($this->types), 'schema_state' => match (true) {
            !$blocks => 'missing', $invalid > 0 => 'malformed', !$this->checks => 'unsupported',
            array_sum(array_column($this->checks, 'incomplete')) > 0 => 'incomplete', default => 'complete',
        }, 'checks' => array_values($this->checks), 'qa_pairs' => $this->pairs, 'qa_details' => $details,
            'author' => $this->author, 'published' => $this->published, 'modified' => $this->modified];
    }
}
