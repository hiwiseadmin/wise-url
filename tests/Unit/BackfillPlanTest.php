<?php

declare(strict_types=1);

namespace wise\url\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\url\core\BackfillPlan;

final class BackfillPlanTest extends TestCase
{
    /**
     * @param array<int, array<string, mixed>> $rows
     */
    private function row(string $type, int $id, string $path, string $prefix = '/docs/'): array
    {
        return [
            'site_id'     => 2,
            'prefix'      => $prefix,
            'host'        => '',
            'entity_type' => $type,
            'entity_id'   => $id,
            'url_path'    => $path,
            'scheme_version' => 1,
        ];
    }

    public function testSamePathIsUnchanged(): void
    {
        $plan = BackfillPlan::diff(
            [$this->row('doc', 5, 'overview.html')],
            [$this->row('doc', 5, 'overview.html')]
        );

        self::assertSame(1, $plan['counts'][BackfillPlan::ACTION_UNCHANGED]);
        self::assertSame(0, $plan['counts'][BackfillPlan::ACTION_REDIRECT]);
    }

    public function testChangedPathWritesRedirect(): void
    {
        $plan = BackfillPlan::diff(
            [$this->row('doc', 5, 'overview.html')],
            [$this->row('doc', 5, 'guide/overview.html')]
        );

        self::assertSame(1, $plan['counts'][BackfillPlan::ACTION_REDIRECT]);
        self::assertSame('overview.html', $plan['items'][0]['old_path']);
        self::assertSame('guide/overview.html', $plan['items'][0]['new_path']);
    }

    public function testTypeChangeRedirectsToNewType(): void
    {
        $plan = BackfillPlan::diff(
            [$this->row('doc', 5, 'overview.html')],
            [$this->row('doc_tree', 5, 'doc/guide/overview.html')]
        );

        self::assertSame(1, $plan['counts'][BackfillPlan::ACTION_REDIRECT]);
        self::assertSame('doc_tree', $plan['items'][0]['type']);
        self::assertSame('doc/guide/overview.html', $plan['items'][0]['new_path']);
    }

    public function testMissingEntityBecomesGone(): void
    {
        $plan = BackfillPlan::diff(
            [$this->row('doc', 5, 'overview.html')],
            []
        );

        self::assertSame(1, $plan['counts'][BackfillPlan::ACTION_GONE]);
        self::assertSame(0, $plan['counts'][BackfillPlan::ACTION_REDIRECT]);
    }

    public function testPathReclaimedByOtherEntityIsConflict(): void
    {
        $plan = BackfillPlan::diff(
            [$this->row('doc', 5, 'overview.html')],
            [
                $this->row('doc', 5, 'archive/overview.html'),
                $this->row('doc', 9, 'overview.html'),
            ]
        );

        self::assertSame(1, $plan['counts'][BackfillPlan::ACTION_CONFLICT]);
        self::assertSame(0, $plan['counts'][BackfillPlan::ACTION_REDIRECT]);
    }

    public function testDuplicateOldPathCountedOnce(): void
    {
        $plan = BackfillPlan::diff(
            [
                $this->row('doc', 5, 'overview.html'),
                $this->row('doc_tree', 5, 'overview.html'),
            ],
            [$this->row('doc', 5, 'renamed.html')]
        );

        self::assertSame(1, $plan['counts'][BackfillPlan::ACTION_REDIRECT]);
        self::assertSame(1, $plan['counts'][BackfillPlan::ACTION_SKIPPED]);
    }

    public function testEmptyRowsAreSkipped(): void
    {
        $plan = BackfillPlan::diff(
            [
                ['site_id' => 2, 'prefix' => '/docs/', 'host' => '', 'entity_type' => 'doc', 'entity_id' => 5, 'url_path' => ''],
                ['site_id' => 2, 'prefix' => '/docs/', 'host' => '', 'entity_type' => '', 'entity_id' => 5, 'url_path' => 'x.html'],
            ],
            []
        );

        self::assertSame(2, $plan['counts'][BackfillPlan::ACTION_SKIPPED]);
        self::assertSame([], $plan['items']);
    }
}
