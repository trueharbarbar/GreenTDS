<?php

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../../code/macros.php';

final class MacrosEmptyValueTest extends TestCase
{
    private function processor(array $params): MacrosProcessor
    {
        return new MacrosProcessor(null, ['params' => $params], 'CLICK123', 'USER1');
    }

    public function testCustomParamIsSubstituted(): void
    {
        $url = $this->processor(['s3' => 'Adset 1'])
            ->replace_url_macros('https://offer.test/go?id={clickid}&sub3={c.s3}');
        $this->assertSame('https://offer.test/go?id=CLICK123&sub3=Adset+1', $url);
    }

    public function testMissingCustomParamIsSentEmpty(): void
    {
        // No clickid => no DB fallback; only the in-memory click params are used.
        $url = (new MacrosProcessor(null, ['params' => []], '', ''))
            ->replace_url_macros('https://offer.test/go?w=incognito7&sub2=&sub3={c.s3}&sub4=');
        $this->assertSame('https://offer.test/go?w=incognito7&sub2=&sub3=&sub4=', $url);
        $this->assertStringNotContainsString('c.s3', $url);
    }

    public function testUnknownMacroIsSentEmpty(): void
    {
        $url = $this->processor([])->replace_url_macros('https://offer.test/go?x={no_such_macro}&y=1');
        $this->assertSame('https://offer.test/go?x=&y=1', $url);
    }
}
