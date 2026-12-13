<?php
declare(strict_types=1);

namespace Batoi\Press\Application;

use Batoi\Press\Core\Config;

final class HealthEvidence
{
    public static function unavailable(string $reason): array
    {
        return ['state' => 'unavailable', 'reason' => $reason, 'source' => null, 'observed_at' => null];
    }

    public static function row(string $path, ?bool $included, array $render, bool $savedDescription): array
    {
        $facts = $render['facts'] ?? [];
        $seo = array_intersect_key($facts, array_flip(['title_count','title_present','description_present',
            'canonical_count','canonical_matches','images_missing_alt','robots','nofollow']));
        $aeo = array_intersect_key($facts, array_flip(['h1_count','h2_present','main_present','json_ld_blocks',
            'json_ld_invalid','schema_state','checks','qa_pairs','qa_details','author','published','modified']));
        return ['public_path' => $path, 'observed_at' => $render['observed_at'] ?? null,
            'seo' => ['saved_description' => $savedDescription, 'in_sitemap' => $included] + $seo,
            'aeo' => $aeo ?: null];
    }

    public static function summarize(Config $config, array $content, array $rows, int $now): array
    {
        $total = $content['eligible'];
        $count = $content['local_render_evaluated'];
        $configId = $config->integrations()['analytics_measurement_id'] ?? '';
        $configured = is_string($configId) && preg_match('/^G-[A-Z0-9]{4,20}$/iD', $configId) === 1;
        $at = HealthAssessment::utc($now);
        $reason = $total === 0 ? 'no_eligible_records' : $content['reason'];
        $base = ['state' => $total === 0 ? 'inapplicable' : $content['state'], 'reason' => $reason,
            'source' => 'render', 'observed_at' => $at, 'eligible' => $total, 'evaluated' => $count];
        $included = $checked = $excluded = $supported = $incomplete = $qa = $posts = $authors = $published = $modified = $tags = 0;
        foreach ($rows as $key => $row) {
            if (!isset($row['seo'])) continue;
            if (isset($row['seo']['in_sitemap'])) {
                ++$checked;
                $included += (int)$row['seo']['in_sitemap'];
            }
            $facts = $row['aeo'];
            if (!$facts) continue;
            if (in_array($row['seo']['robots'], ['noindex','conflict'], true)) ++$excluded;
            if ($facts['checks']) ++$supported;
            if (array_sum(array_column($facts['checks'], 'incomplete'))) ++$incomplete;
            if ($facts['qa_pairs'] || $facts['qa_details']) ++$qa;
            if (str_starts_with($key, 'post:')) {
                ++$posts;
                $authors += (int)$facts['author'];
                $published += (int)$facts['published'];
                $modified += (int)$facts['modified'];
            }
            $tags += (int)$row['tag_output'];
        }
        $seo = ['source' => 'render_and_local_sitemap', 'sitemap_evaluated' => $checked,
            'in_sitemap' => $checked ? $included : null, 'noindex' => $count ? $excluded : null] + $base;
        if ($total && $checked < $total && !$reason) {
            $seo['state'] = 'partial';
            $seo['reason'] = 'sitemap_unavailable';
        }
        $aeo = $base + ['supported_records' => $count ? $supported : null,
            'incomplete_records' => $supported ? $incomplete : null, 'qa_records' => $count ? $qa : null,
            'posts_evaluated' => $posts, 'with_author' => $posts ? $authors : null,
            'with_published' => $posts ? $published : null, 'with_modified' => $posts ? $modified : null];
        $analytics = ['source' => 'configuration_and_render', 'configured' => $configured,
            'tag_records' => $count ? $tags : null, 'delivery' => null] + $base;
        if (!$configured && $configId !== '') {
            $analytics['state'] = 'partial';
            $analytics['reason'] = 'invalid_configuration';
        }
        return compact('seo', 'aeo', 'analytics');
    }
}
