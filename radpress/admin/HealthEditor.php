<?php
declare(strict_types=1);

namespace Batoi\Press\Admin;

use Batoi\Press\Application\HealthReports;
use Batoi\Press\Content\PublicationState;
use Batoi\Press\Core\{Config, View};

final class HealthEditor
{
    public static function fields(Config $config, string $type, ?array $record): array
    {
        $fields = ['body' => '', 'seo' => ''];
        if ($record === null || !PublicationState::isPublic($record)) return $fields;
        try {
            $findings = (new HealthReports($config))->forRecord($type, (string)($record['id'] ?? ''), (string)$record['slug']);
        } catch (\Throwable) {
            return $fields;
        }
        foreach ($findings as $finding) {
            $field = preg_match('/^(?:missing_seo|description|canonical|title)/', $finding['code']) ? 'seo' : 'body';
            $source = $finding['source'] === 'saved_content' ? 'Saved fields' : 'Local public rendering';
            $fields[$field] .= '<li><strong>' . View::text($source) . '</strong> · ' . View::text($finding['action']) . '</li>';
        }
        foreach ($fields as &$html) {
            if ($html === '') continue;
            $preview = $findings[0]['public_path'];
            $html = '<div class="bp-field-wide bp-notice"><p><strong>Hosting Health findings</strong></p><ul>' . $html . '</ul>'
                . '<p><a href="' . View::text($preview) . '" target="_blank" rel="noopener">Preview saved public version</a></p></div>';
        }
        unset($html);
        return $fields;
    }
}
