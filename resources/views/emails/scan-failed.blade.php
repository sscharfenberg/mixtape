The MixTape library scan (php artisan app:update) failed and was aborted.

Host:    {!! $host !!}
Error:   {!! $exceptionClass !!}
Message: {!! $summary !!}
Where:   {!! $location !!}

Trace (truncated):
{!! $trace !!}

--
Automated alert from app:update. Full detail is in storage/logs/library.log on the host.
{{--
    RAW ECHOES ON PURPOSE — {!! !!}, never {{ }}. This view is the PLAIN-TEXT body
    (App\Mail\LibraryScanFailed sends it as `new Content(text: …)`, with no HTML part), so
    there is no HTML context for anything to be injected into. {{ }} would HTML-escape
    anyway and the alert would print "Guns N&#039; Roses" and "&amp;" in file paths.
    At the end of the file because Laravel does not trim a text body: a comment on top
    would leave a blank first line.
--}}
