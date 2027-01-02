<?php

namespace Tests\Unit;

use Modules\DocumentaryProcedure\Models\DocumentaryProcess;
use PHPUnit\Framework\TestCase;

class DocumentaryProcessStageParsingTest extends TestCase
{
    public function test_empty_process_stage_values_are_an_empty_array(): void
    {
        self::assertSame([], $this->parse(null));
        self::assertSame([], $this->parse(''));
        self::assertSame([], $this->parse('   '));
        self::assertSame([], $this->parse('0,0'));
    }

    public function test_only_positive_stage_ids_are_returned(): void
    {
        self::assertSame([5, 2], $this->parse('5,0,-1,2'));
    }

    private function parse(?string $value): array
    {
        $method = new \ReflectionMethod(DocumentaryProcess::class, 'makeArray');
        $method->setAccessible(true);

        return $method->invoke(null, $value);
    }
}
