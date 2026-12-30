<?php

declare(strict_types=1);

namespace wise\url\test\Unit;

use PHPUnit\Framework\TestCase;
use wise\url\core\Rule;
use wise\url\core\Scheme;

final class SchemeRepositoryTest extends TestCase
{
    /**
     * 新增列读取 + 2.0 排序（priority DESC → 字面量权重 DESC → token 数 ASC → id ASC）
     */
    public function testFromRowsLoadsRichFieldsAndSorts(): void
    {
        $row = [
            'id'            => 9,
            'app'           => 'wisecms',
            'prefix'        => '/',
            'name'          => '富规则方案',
            'mode'          => 'tracked',
            'suffix'        => '.html',
            'version'       => 3,
            'source_preset' => 'system.flex',
        ];

        $ruleRows = [
            [
                'id' => 11, 'type' => 'content', 'variant' => 'detail',
                'pattern' => '/{catdir}/{slug}.html', 'priority' => 100,
                'name' => '内容', 'kind' => 'entity', 'constraints' => '{"slug":"[a-z0-9-]+"}',
                'generate' => 1, 'stop' => 0, 'status' => 1,
            ],
            [
                'id' => 12, 'type' => 'go', 'variant' => 'redirect',
                'pattern' => '/go/{slug}', 'priority' => 1000,
                'name' => '短链', 'kind' => 'redirect', 'target' => '/new/{slug}.html',
                'status_code' => 302, 'keep_query' => 1, 'generate' => 0, 'stop' => 1, 'status' => 1,
            ],
            [
                'id' => 13, 'type' => 'category', 'variant' => 'list',
                'pattern' => '/{catdir}/', 'priority' => 100,
                'name' => '栏目', 'kind' => 'entity', 'generate' => 1, 'status' => 1,
            ],
            [
                'id' => 14, 'type' => 'page', 'variant' => 'detail',
                'pattern' => '/{alias}.html', 'priority' => 50,
                'name' => '单页', 'kind' => 'entity', 'generate' => 1, 'status' => 1,
            ],
            [
                'id' => 15, 'type' => 'promo', 'variant' => 'detail',
                'pattern' => '/promo/{slug}.html', 'priority' => 200,
                'name' => '活动', 'kind' => 'handler', 'generate' => 0, 'status' => 1,
            ],
        ];

        $scheme = Scheme::fromRows($row, $ruleRows);

        self::assertSame(9, $scheme->id);
        self::assertSame('富规则方案', $scheme->name);

        self::assertSame([12, 15, 11, 13, 14], array_map(static fn (Rule $r): int => $r->id, $scheme->ruleList));

        $redirect = $scheme->ruleList[0];
        self::assertTrue($redirect->isRedirect());
        self::assertSame('/new/{slug}.html', $redirect->target);
        self::assertSame(302, $redirect->statusCode);
        self::assertTrue($redirect->keepQuery);
        self::assertFalse($redirect->generate);
        self::assertTrue($redirect->stop);

        $content = $scheme->ruleList[2];
        self::assertSame(['slug' => '[a-z0-9-]+'], $content->constraints);

        self::assertSame('/{catdir}/{slug}.html', $scheme->patternFor('content', 'detail'));
        self::assertSame('/{catdir}/', $scheme->patternFor('category', 'list'));
        self::assertSame('/{alias}.html', $scheme->patternFor('page', 'detail'));
        self::assertNull($scheme->patternFor('go', 'redirect'));
        self::assertNull($scheme->patternFor('promo', 'detail'));
    }

    /**
     * 旧库行（无新列）默认值兼容：kind=entity / generate=true / stop=false / priority=0
     */
    public function testOldRowsGetBackwardCompatibleDefaults(): void
    {
        $row = [
            'id' => 1, 'app' => 'wisecms', 'prefix' => '/', 'name' => '旧方案',
            'mode' => 'tracked', 'suffix' => '.html', 'version' => 1,
        ];

        $ruleRows = [
            ['id' => 1, 'type' => 'content', 'variant' => 'detail', 'pattern' => '/article/{catdir}/{slug}.html', 'priority' => 0, 'status' => 1],
            ['id' => 2, 'type' => 'page', 'variant' => 'detail', 'pattern' => '/page/{alias}.html', 'priority' => 0, 'status' => 1],
        ];

        $scheme = Scheme::fromRows($row, $ruleRows);

        self::assertCount(2, $scheme->ruleList);
        foreach ($scheme->ruleList as $rule) {
            self::assertSame(Rule::KIND_ENTITY, $rule->kind);
            self::assertTrue($rule->generate);
            self::assertFalse($rule->stop);
            self::assertSame(0, $rule->priority);
            self::assertSame([], $rule->constraints);
            self::assertNull($rule->regex);
            self::assertNull($rule->target);
            self::assertSame(301, $rule->statusCode);
        }

        self::assertSame(['content', 'page'], array_keys($scheme->rules));
        self::assertSame(['content', 'page'], array_keys((new \wise\url\core\Scheme(
            1, 'wisecms', '/', '旧方案', Scheme::MODE_TRACKED, '.html', $scheme->rules
        ))->rules));
    }

    /**
     * 停用规则保留在 ruleList 供后台恢复，但不进入 1.0 兼容映射；归档行直接忽略
     */
    public function testDisabledAndArchivedRowsHandling(): void
    {
        $row = [
            'id' => 2, 'app' => 'wisecms', 'prefix' => '/', 'name' => '启停测试',
            'mode' => 'tracked', 'suffix' => '.html', 'version' => 1,
        ];
        $ruleRows = [
            [
                'id' => 21, 'type' => 'page', 'variant' => 'detail',
                'pattern' => '/{alias}.html', 'priority' => 100, 'status' => 0,
            ],
            [
                'id' => 22, 'type' => 'page', 'variant' => 'detail',
                'pattern' => '/p/{alias}.html', 'priority' => 50, 'status' => 1,
            ],
            [
                'id' => 23, 'type' => 'content', 'variant' => 'detail',
                'pattern' => '/{catdir}/{slug}.html', 'priority' => 10, 'status' => 1,
                'archived' => 1,
            ],
        ];

        $scheme = Scheme::fromRows($row, $ruleRows);

        self::assertSame([21, 22], array_map(static fn (Rule $r): int => $r->id, $scheme->ruleList));
        self::assertSame(0, $scheme->ruleList[0]->status);
        self::assertSame(1, $scheme->ruleList[1]->status);

        self::assertSame('/p/{alias}.html', $scheme->patternFor('page', 'detail'));
        self::assertNull($scheme->patternFor('content', 'detail'));
    }

    public function testRuleToRowEncodesConstraintsAndBooleans(): void
    {
        $rule = Rule::fromArray([
            'id'          => 8,
            'type'        => 'go',
            'variant'     => 'redirect',
            'pattern'     => '/go/{slug}',
            'name'        => '跳转',
            'kind'        => 'redirect',
            'constraints' => ['slug' => '[a-z-]+'],
            'target'      => '/new/{slug}.html',
            'status_code' => 302,
            'keep_query'  => true,
            'generate'    => false,
            'stop'        => true,
            'priority'    => 50,
            'pair_key'    => 'go:redirect',
            'owner'       => 'wisecms',
            'status'      => 1,
        ]);

        $row = $rule->toRow();

        self::assertArrayNotHasKey('id', $row);
        self::assertSame('{"slug":"[a-z-]+"}', $row['constraints']);
        self::assertSame(1, $row['keep_query']);
        self::assertSame(0, $row['generate']);
        self::assertSame(1, $row['stop']);
        self::assertSame(302, $row['status_code']);
        self::assertSame('redirect', $row['kind']);

        $restored = Rule::fromArray($row);
        self::assertSame(['slug' => '[a-z-]+'], $restored->constraints);
        self::assertTrue($restored->keepQuery);
        self::assertTrue($restored->stop);
    }

    public function testEmptyConstraintsSerializeAsNull(): void
    {
        $rule = new Rule(type: 'page', pattern: '/{alias}.html');

        self::assertNull($rule->toRow()['constraints']);
        self::assertSame(0, $rule->toRow()['keep_query']);
        self::assertSame(1, $rule->toRow()['generate']);
    }

    public function testRuleSortTieBreakers(): void
    {
        $rules = [
            new Rule(id: 1, type: 'a', pattern: '/{slug}.html', priority: 0),
            new Rule(id: 2, type: 'b', pattern: '/news/{slug}.html', priority: 0),
            new Rule(id: 3, type: 'c', pattern: '/news/{id}/{slug}.html', priority: 0),
            new Rule(id: 4, type: 'd', pattern: '/p/{slug}.html', priority: 5),
        ];

        usort($rules, static fn (Rule $a, Rule $b): int => Rule::compare($a, $b));

        self::assertSame([4, 3, 2, 1], array_map(static fn (Rule $r): int => $r->id, $rules));
    }
}
