<?php

use Winter\Storm\Html\HtmlBuilder;

class HtmlBuilderTest extends TestCase
{
    public function testStrip()
    {
        $result = with(new HtmlBuilder)->strip('<p>hello</p>');
        $this->assertEquals('hello', $result);
    }

    public function testLimit()
    {
        $result = with(new HtmlBuilder)->limit('<p>The quick brown fox jumped over the lazy dog</p>', 10);
        $this->assertEquals('<p>The quick ...</p>', $result);

        $result = with(new HtmlBuilder)->limit('<p>The quick brown fox’s jumped over the lazy dog</p>', 25, '!!!');
        $this->assertEquals('<p>The quick brown fox’s jum!!!</p>', $result);

        $result = with(new HtmlBuilder)->limit("<p>The quick brown fox jumped over the lazy dog</p><p>The quick brown fox jumped over the lazy dog</p>", 50);
        $this->assertEquals('<p>The quick brown fox jumped over the lazy dog</p><p>The qu...</p>', $result);

        $result = with(new HtmlBuilder)->limit(trim("
            <p>The quick brown fox jumped over the lazy dog</p>\n<p>The quick brown fox jumped over the lazy dog</p>
        "), 60);

        $this->assertEquals(trim("
            <p>The quick brown fox jumped over the lazy dog</p>\n<p>The quick brown...</p>
        "), $result);

        $result = with(new HtmlBuilder)->limit(trim("
            <p>The quick brown fox jumped over the lazy dog</p>\r\n<p>The quick brown fox jumped over the lazy dog</p>
        "), 60);

        $this->assertEquals(trim("
            <p>The quick brown fox jumped over the lazy dog</p>\r\n<p>The quick brown...</p>
        "), $result);

        $result = with(new HtmlBuilder)->limit(trim("
            <p>The quick brown fox jumped          over the lazy dog</p>\r\n<p>The quick brown fox jumped over the lazy dog</p>
        "), 60);

        $this->assertEquals(trim("
            <p>The quick brown fox jumped          over the lazy dog</p>\r\n<p>The quick brown...</p>
        "), $result);

        $result = with(new HtmlBuilder)->limit(trim("
            <p>The quick brown fox jumped over&nbsp;&nbsp;the lazy dog</p>\n<p>The quick brown fox jumped over the lazy dog</p>
        "), 60);

        $this->assertEquals(trim("
            <p>The quick brown fox jumped over&nbsp;&nbsp;the lazy dog</p>\n<p>The quick brow...</p>
        "), $result);
    }

    public function testLimitEncoding()
    {
        $result = with(new HtmlBuilder)->limit('<p>Er hörte leise Schritte hinter sich. Das bedeutete nichts Gutes.</p>', 10);
        $this->assertEquals('<p>Er hörte l...</p>', $result);
    }

    public function testClean()
    {
        $result = with(new HtmlBuilder)->clean('<script>window.location = "http://google.com"</script>');
        $this->assertEquals('window.location = "http://google.com"', $result);

        $result = with(new HtmlBuilder)->clean('<span style="width: expression(alert(\'Ping!\'));"></span>');
        $this->assertEquals('<span ></span>', $result);

        $result = with(new HtmlBuilder)->clean('<a href="javascript: alert(\'Ping!\');">Test</a>');
        $this->assertEquals('<a href="nojavascript... alert(\'Ping!\');">Test</a>', $result);

        $result = with(new HtmlBuilder)->clean('<a href=" &#14;  javascript: alert(\'Ping!\');">Test</a>');
        $this->assertEquals('<a href="nojavascript... alert(\'Ping!\');">Test</a>', $result);

        $result = with(new HtmlBuilder)->clean('<a href=" &#14  javascript: alert(\'Ping!\');">Test</a>');
        $this->assertEquals('<a href="nojavascript... alert(\'Ping!\');">Test</a>', $result);

        $result = with(new HtmlBuilder)->clean('<a href=" &#14;;  javascript: alert(\'Ping!\');">Test</a>');
        $this->assertEquals('<a href="nojavascript... alert(\'Ping!\');">Test</a>', $result);
    }

    public static function unsafeAttributeProvider()
    {
        return [
            'unquoted value'                       => ['<img src=x onerror=alert(1)>', 'onerror'],
            'double quoted value'                  => ['<img src="x" onerror="alert(1)">', 'onerror'],
            'greater than in an earlier value'     => ['<img alt=">" src="x" onerror="alert(1)">', 'onerror'],
            'greater than, unquoted handler'       => ['<img src=">" onerror=alert(1)>', 'onerror'],
            'greater than, single quotes'          => ["<img alt='>' src='x' onerror='alert(1)'>", 'onerror'],
            'greater than, no separator'           => ['<img src=">"onerror=alert(1)>', 'onerror'],
            'no separator'                         => ['<img src="x"onerror=alert(1)>', 'onerror'],
            'slash separator'                      => ['<img src="x"/onerror=alert(1)>', 'onerror'],
            'quote inside an unquoted value'       => ['<img alt=a"b onerror=alert(1)>', 'onerror'],
            'unterminated tag'                     => ['<img src=x onerror=alert(1)//', 'onerror'],
            'unterminated tag, greater than'       => ['<img alt=">" src=x onerror=alert(1)', 'onerror'],
            'upper case'                           => ['<IMG SRC=">" ONERROR=ALERT(1)>', 'onerror'],
            'newline separator'                    => ["<img alt=\">\" src=x\nonerror=alert(1)>", 'onerror'],
            'spaces around the equals sign'        => ['<img alt=">" src=x onerror = alert(1)>', 'onerror'],
            'greater than in a later value'        => ['<img src=x title=">" onerror=alert(1)>', 'onerror'],
            'two handlers'                         => ['<img alt=">" src=x onload=alert(1) onerror=alert(2)>', 'onerror'],
            'handler before other attributes'      => ['<img alt=">" onerror=alert(1) src=x>', 'onerror'],
            'nested quotes'                        => ['<img alt=\'">\' src=x onerror=alert(1)>', 'onerror'],
            'svg element'                          => ['<svg id=">" onload=alert(1)></svg>', 'onload'],
            'details element'                      => ['<details alt=">" ontoggle=alert(1) open></details>', 'ontoggle'],
            'xmlns declaration'                    => ['<img alt=">" xmlns="x" src=x>', 'xmlns'],
            'namespaced xmlns declaration'         => ['<img alt=">" xmlns:xlink="x" src=x>', 'xmlns'],
            'inline style'                         => ['<span alt=">" style="width: expression(alert(1))"></span>', 'style'],
            'equals sign before a name'            => ['<img =foo onerror=alert(1)>', 'onerror'],
            'bare equals sign'                     => ['<img = onerror=alert(1)>', 'onerror'],
            'slash then equals sign'               => ['<img /=foo onerror=alert(1)>', 'onerror'],
            'repeated equals signs'                => ['<img ==foo onerror=alert(1)>', 'onerror'],
        ];
    }

    /**
     * @dataProvider unsafeAttributeProvider
     */
    public function testCleanRemovesUnsafeAttributes($html, $attribute)
    {
        $result = with(new HtmlBuilder)->clean($html);

        $this->assertStringNotContainsStringIgnoringCase($attribute, $result);
    }

    public static function safeMarkupProvider()
    {
        return [
            'heading'                          => ["# Hello\n"],
            'emphasis'                         => ["**bold** and _italic_\n"],
            'link with an ampersand'           => ["[x](https://example.com/a?b=1&c=2)\n"],
            'table'                            => ["| a | b |\n|---|---|\n| 1 | 2 |\n"],
            'list'                             => ["- one\n- two\n"],
            'block quote'                      => ["> quoted text\n"],
            'code fence'                       => ["```php\n<?php echo 'hi';\n```\n"],
            'inline code'                      => ['use `onerror=alert(1)` carefully'],
            'prose mentioning an attribute'    => ['Set onboarding=true in the config.'],
            'prose mentioning a handler'       => ['The onclick= attribute is removed.'],
            'inline html'                      => ['some <b>bold</b> and <em>italic</em> text'],
            'greater than in an attribute'     => ['<img alt="a > b" src="x.png">'],
            'greater than in a title'          => ['<a href="/x" title="a > b">x</a>'],
            'path beginning with on'           => ['<a href="https://example.com/one=1">x</a>'],
            'attribute text inside a value'    => ['<img alt="x onerror=alert(1)" src="y.png">'],
            'data attributes'                  => ['<div data-one="1" data-two="2">x</div>'],
            'framework bound attributes'       => ['<button v-on:click="go" x-on:click="go" @click="go">x</button>'],
            'several attributes'               => ['<img src="a.png" alt="a" title="t" width="10">'],
            'self closing tags'                => ['<br /><hr />'],
            'html entities'                    => ['a &amp; b &lt; c'],
            'html comment'                     => ["Intro\n\n<!-- more -->\n\nBody"],
            'comment with markup inside'       => ['<!-- <b>note</b> --><p>x</p>'],
        ];
    }

    /**
     * @dataProvider safeMarkupProvider
     */
    public function testCleanPreservesSafeMarkup($html)
    {
        $this->assertEquals($html, with(new HtmlBuilder)->clean($html));
    }

    public static function contextEndingInAValueProvider()
    {
        $img = '<img src=x onerror=alert(1)>';

        return [
            'comment'                  => ['<!--<p title="-->' . $img . '">'],
            'comment, entity encoded'  => ['<!--<p title="-->&#60;img src=x onerror=alert(1)>">'],
            'noscript'                 => ['<noscript><p title="</noscript>' . $img . '"></p></noscript>'],
            'textarea'                 => ['<textarea><p title="</textarea>' . $img . '">'],
            'xmp'                      => ['<xmp><p title="</xmp>' . $img . '">'],
            'noembed'                  => ['<noembed><p title="</noembed>' . $img . '">'],
            'noframes'                 => ['<noframes><p title="</noframes>' . $img . '">'],
            'cdata section'            => ['<svg><![CDATA[<p title="]]>' . $img . '">'],
            'processing instruction'   => ['<?<p title=">' . $img . '">'],
            'bogus comment'            => ['<!x <p title=">' . $img . '">'],
            'bogus end tag'            => ['</ <p title=">' . $img . '">'],
            'single quotes'            => ["<!--<p title='-->" . $img . "'>"],
        ];
    }

    /**
     * A tag inside a comment or raw-text element whose quoted value holds the end of that context:
     * the browser reads whatever follows the end as markup, so it must not be left a tag to open.
     *
     * @dataProvider contextEndingInAValueProvider
     */
    public function testCleanLeavesNoTagInsideAValue($html)
    {
        $result = with(new HtmlBuilder)->clean($html);

        $this->assertStringNotContainsStringIgnoringCase('<img', $result);
    }

    public static function controlCharacterProvider()
    {
        $cases = [];

        foreach (range(0x00, 0x20) as $code) {
            $cases[sprintf('U+%04X', $code)] = [chr($code)];
        }

        return $cases;
    }

    /**
     * Only tab, line feed, form feed, carriage return and space are whitespace in HTML. Any other control character belongs to the name or unquoted value it appears in, so a quote after it does not open a value, and a handler that follows is an attribute of its own.
     *
     * @dataProvider controlCharacterProvider
     */
    public function testCleanReadsControlCharactersAsABrowserDoes($character)
    {
        $isWhitespace = in_array($character, ["\t", "\n", "\f", "\r", ' '], true);

        $templates = [
            'before a double quoted value'  => '<img alt=%s"a onerror=alert(1) b">',
            'before a single quoted value'  => "<img alt=%s'a onerror=alert(1) b'>",
            'after a space, before a value' => '<img alt= %s"a onerror=alert(1) b">',
            'before a space and a value'    => '<img alt=%s "a onerror=alert(1) b">',
            'inside an unquoted value'      => '<img alt=a%sb="c onerror=alert(1) d">',
            'inside the tag name'           => '<img%sb="c onerror=alert(1) d">',
        ];

        foreach ($templates as $position => $template) {
            $html = sprintf($template, $character);
            $result = with(new HtmlBuilder)->clean($html);

            if ($isWhitespace) {
                $this->assertSame($html, $result, $position);
            } else {
                $this->assertStringNotContainsString('onerror', $result, $position);
            }
        }
    }

    /**
     * @dataProvider controlCharacterProvider
     */
    public function testCleanRemovesUnsafeAttributesBesideControlCharacters($character)
    {
        $templates = [
            'after the tag name'     => '<img%s onerror=alert(1)>',
            'before the name'        => '<img alt="a" %sonerror=alert(1)>',
            'between two names'      => '<img alt%sonerror=alert(1)>',
            'before the equals sign' => '<img alt="a" onerror%s=alert(1)>',
            'after the equals sign'  => '<img alt="a" onerror=%salert(1)>',
            'after a quoted value'   => '<img alt="a"%sonerror=alert(1)>',
            'after a slash'          => '<img alt="a" /%sonerror=alert(1)>',
        ];

        foreach ($templates as $position => $template) {
            $result = with(new HtmlBuilder)->clean(sprintf($template, $character));

            $this->assertStringNotContainsString('onerror', $result, $position);
        }
    }

    public static function equalsSignStartingANameProvider()
    {
        return [
            'repeated equals signs'              => ['<img =="a b="c onerror=alert(1) d">'],
            'repeated equals signs, whitespace'  => ['<img == "a b="c onerror=alert(1) d">'],
            'repeated equals signs, slash'       => ['<img a/=="a b="c onerror=alert(1) d">'],
            'separated equals signs'             => ['<img = = "a b="c onerror=alert(1) d">'],
            'repeated equals signs, single'      => ["<img =='a b='c onerror=alert(1) d'>"],
        ];
    }

    /**
     * An "=" where a name is expected starts that name, so a second one is followed by a value.
     *
     * @dataProvider equalsSignStartingANameProvider
     */
    public function testCleanReadsAnEqualsSignAsTheStartOfAName($html)
    {
        $result = with(new HtmlBuilder)->clean($html);

        $this->assertStringNotContainsString('onerror', $result);
    }

    public static function lessThanInANameProvider()
    {
        return [
            'after a comment ends in a value' => ['<!--<p title="-->" a<img="b onerror=alert(1) c">'],
            'name the browser reads as text'  => ["<\u{17F} a<img=\"b onerror=alert(1) c\">"],
        ];
    }

    /**
     * @dataProvider lessThanInANameProvider
     */
    public function testCleanLeavesNoTagInsideAName($html)
    {
        $result = with(new HtmlBuilder)->clean($html);

        $this->assertStringNotContainsString('<img', $result);
    }

    public function testCleanEncodesLessThanInAValue()
    {
        $result = with(new HtmlBuilder)->clean('<img alt="a < b" title=\'<b>\' src="x.png">');

        $this->assertEquals('<img alt="a &lt; b" title=\'&lt;b>\' src="x.png">', $result);
    }

    public function testCleanRemovesRawTextElements()
    {
        $result = with(new HtmlBuilder)->clean('<noscript>a</noscript><textarea>b</textarea><xmp>c</xmp><noembed>d</noembed><noframes>e</noframes><plaintext>f');

        $this->assertEquals('abcdef', $result);
    }

    public function testCleanKeepsTheAttributesSurroundingARemovedOne()
    {
        $result = with(new HtmlBuilder)->clean('<img alt=">" onerror=alert(1) src="y.png" title="t">');

        $this->assertStringNotContainsString('onerror', $result);
        $this->assertStringContainsString('alt=">"', $result);
        $this->assertStringContainsString('src="y.png"', $result);
        $this->assertStringContainsString('title="t"', $result);
    }
}
