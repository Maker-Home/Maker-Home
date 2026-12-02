<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Every call a page made of the test's transport, in order, each by its method, its path and the names of its
 * query's fields, so a test holds the calls a page makes when it opens (docs/codingStandards.md, Pages).
 */
trait CallsMade
{
    /**
     * Every call made, in order.
     *
     * @return list<string>
     */
    private function callsMade(): array
    {
        return array_map(static function (array $call): string {
            $fields = array_keys($call['query']);
            sort($fields);

            return trim($call['method'].' '.$call['path'].' '.implode(',', $fields));
        }, $this->api->calls);
    }
}
