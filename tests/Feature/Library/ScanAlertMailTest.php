<?php

namespace Tests\Feature\Library;

use App\Mail\LibraryAreasEmpty;
use App\Mail\LibraryDeletionsWithheld;
use App\Mail\LibraryScanFailed;
use App\Mail\LibraryScanSkipped;
use Illuminate\Mail\Mailable;
use Tests\TestCase;

/**
 * The four `app:update` alerts are PLAIN TEXT (`new Content(text: …)`, no HTML part), and a
 * music library is full of the characters HTML escapes: "Guns N' Roses", "Simon & Garfunkel".
 * Blade's `{{ }}` escapes regardless of where the output goes, so the operator would read
 * `N&#039;` and `&amp;` in a path they are meant to go and find. These pin that each body prints
 * the characters as they are, and that each mailable really has no HTML part for them to be
 * unsafe in — the second is what makes the first correct.
 */
class ScanAlertMailTest extends TestCase
{
    /** A path carrying both characters HTML would escape, as a real library holds them. */
    private const PATH = "/var/media/music/Guns N' Roses/Simon & Garfunkel <Live>.mp3";

    /** The skipped-files summary prints each path and getID3's reason verbatim. */
    public function test_the_skipped_files_summary_prints_paths_as_they_are(): void
    {
        $mail = new LibraryScanSkipped(
            skipped: [['path' => self::PATH, 'reason' => "Couldn't read the ID3v2 header & frames"]],
            total: 1,
            host: 'debbie',
        );

        $this->assertPlainText($mail, [self::PATH, "Couldn't read the ID3v2 header & frames"]);
    }

    /** The fatal-error alert prints the message, location and trace verbatim. */
    public function test_the_scan_failed_alert_prints_the_error_as_it_is(): void
    {
        $mail = new LibraryScanFailed(
            summary: 'Unable to open "'.self::PATH.'"',
            exceptionClass: 'RuntimeException',
            location: "app/Services/Library/Scanner.php:42 (Guns N' Roses)",
            host: 'debbie',
            trace: '#0 '.self::PATH,
        );

        $this->assertPlainText($mail, ['Unable to open "'.self::PATH.'"', "Scanner.php:42 (Guns N' Roses)", '#0 '.self::PATH]);
    }

    /** The empty-area alert prints the area's name verbatim. */
    public function test_the_empty_area_alert_prints_the_area_as_it_is(): void
    {
        $mail = new LibraryAreasEmpty(areas: [['area' => "rock & roll's", 'rows' => 12]], host: 'debbie');

        $this->assertPlainText($mail, ["rock & roll's: found 0 files; 12 row(s) left intact"]);
    }

    /**
     * The withheld-deletions alert prints the area's name verbatim, with the rows kept of how
     * many, and names the flag that lifts the guard — the operator's one alternative to fixing
     * the mount.
     */
    public function test_the_withheld_deletions_alert_prints_the_area_as_it_is(): void
    {
        $mail = new LibraryDeletionsWithheld(areas: [['area' => "rock & roll's", 'withheld' => 1203, 'rows' => 9949]], host: 'debbie');

        $this->assertPlainText($mail, [
            "rock & roll's: 1203 of 9949 row(s) have no file; none deleted",
            'more than 50 rows AND more than'."\n".'10% of the area',
            'php artisan app:update --allow-mass-delete',
        ]);
    }

    /**
     * Assert the mailable is text-only, that its body carries every expected string unescaped and
     * no HTML entity at all, and that the explanatory Blade comment at the foot of the view does
     * not leak into what is sent.
     *
     * @param  list<string>  $expected  strings that must appear exactly as given
     */
    private function assertPlainText(Mailable $mail, array $expected): void
    {
        $content = $mail->content();
        $this->assertNull($content->html, 'An HTML part would make the raw echoes unsafe.');
        $this->assertNull($content->view, 'An HTML part would make the raw echoes unsafe.');
        $this->assertNotNull($content->text);

        foreach ($expected as $string) {
            $mail->assertSeeInText($string);
        }
        $mail->assertDontSeeInText('&#039;');
        $mail->assertDontSeeInText('&amp;');
        $mail->assertDontSeeInText('&lt;');
        $mail->assertDontSeeInText('RAW ECHOES');
    }
}
