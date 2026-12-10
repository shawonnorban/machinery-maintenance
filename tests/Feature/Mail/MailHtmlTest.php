<?php

declare(strict_types=1);

namespace Tests\Feature\Mail;

use App\Modules\Mail\Support\MailHtml;
use Tests\TestCase;

/**
 * Mail step 3 (AnnotechERP 40): a mail's HTML made safe to show — no script
 * in any form, links only http(s)/mailto and opening apart, pictures from
 * the internet held back until asked for (a tracking pixel tells the sender
 * the mail was opened), the mail's own pictures in place, Bangla intact.
 */
class MailHtmlTest extends TestCase
{
    public function test_script_in_every_form_goes(): void
    {
        $html = '<p onclick="steal()">Hi <b>team</b></p><script>alert(1)</script><img src="x" onerror="alert(2)">'
            .'<a href="javascript:alert(3)">click</a><iframe src="https://evil.test"></iframe><form action="https://evil.test"><input name="p"></form>'
            .'<svg onload="alert(4)"></svg><object data="x.swf"></object><meta http-equiv="refresh" content="0;url=https://evil.test"><base href="https://evil.test/">';
        $out = MailHtml::clean($html)['html'];

        foreach (['script', 'onclick', 'onerror', 'javascript:', 'iframe', '<form', '<input', 'svg', 'onload', 'object', 'meta', 'base', 'evil.test'] as $bad) {
            $this->assertStringNotContainsStringIgnoringCase($bad, $out, "{$bad} must not survive");
        }
        $this->assertStringContainsString('<b>team</b>', $out);
    }

    public function test_links_open_apart_and_only_web_or_mail_addresses_stay(): void
    {
        $out = MailHtml::clean('<a href="https://norbangroup.com/po">PO</a> <a href="mailto:rafiq@ca.test">mail</a> <a href="file:///etc/passwd">f</a>')['html'];
        $this->assertStringContainsString('href="https://norbangroup.com/po" target="_blank" rel="noopener noreferrer"', $out);
        $this->assertStringContainsString('href="mailto:rafiq@ca.test"', $out);
        $this->assertStringNotContainsString('file:', $out);
    }

    public function test_pictures_from_the_internet_wait_until_asked_and_the_mails_own_show(): void
    {
        $html = '<img src="https://track.example/pixel.gif"><div style="background:url(https://track.example/bg.png);position:fixed">x</div>'
            .'<style>body{background:url("https://track.example/b.png")} @import url(https://evil.test/a.css);</style><img src="cid:logo@ca.test">';
        $inline = ['logo@ca.test' => 'data:image/png;base64,iVBORw0KGgo='];

        $held = MailHtml::clean($html, $inline);
        $this->assertSame(3, $held['blocked']);
        $this->assertStringNotContainsString('track.example', $held['html']);
        $this->assertStringNotContainsString('@import', $held['html']);
        $this->assertStringContainsString('position:static', $held['html']);
        $this->assertStringContainsString('src="data:image/png;base64,iVBORw0KGgo="', $held['html']);

        $shown = MailHtml::clean($html, $inline, remote: true);
        $this->assertSame(0, $shown['blocked']);
        $this->assertStringContainsString('src="https://track.example/pixel.gif"', $shown['html']);
        $this->assertStringNotContainsString('evil.test', $shown['html']);
    }

    public function test_bangla_and_tables_come_through_as_written(): void
    {
        $out = MailHtml::clean('<html><body><table border="1"><tr><td colspan="2">প্রিয় সবাই, অগ্নি মহড়া</td></tr></table><o:p>&nbsp;</o:p></body></html>')['html'];
        $this->assertStringContainsString('<td colspan="2">প্রিয় সবাই, অগ্নি মহড়া</td>', $out);
        $this->assertStringNotContainsString('<html', $out);
        $this->assertStringNotContainsString('o:p', $out);
    }
}
