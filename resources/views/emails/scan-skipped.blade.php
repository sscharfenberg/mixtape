The MixTape library scan (php artisan app:update) finished, but {!! $total !!} file(s)
could not be read and were skipped (the rest of the library imported normally).

Host: {!! $host !!}

@foreach ($skipped as $s)
- {!! $s['path'] !!}
    {!! $s['reason'] !!}

@endforeach
@if (count($skipped) < $total)
… and {!! $total - count($skipped) !!} more (see storage/logs/library.log for the full list).
@endif
These are usually malformed files (a bad rip or broken tags). Re-muxing often fixes
them, e.g.: ffmpeg -i "in.mp3" -c copy "fixed.mp3" — then re-run app:update.

--
Automated summary from app:update. Full detail is in storage/logs/library.log on the host.
{{--
    RAW ECHOES ON PURPOSE — {!! !!}, never {{ }}. This view is the PLAIN-TEXT body
    (App\Mail\LibraryScanSkipped sends it as `new Content(text: …)`, with no HTML part), so
    there is no HTML context for anything to be injected into. {{ }} would HTML-escape
    anyway and the alert would print "Guns N&#039; Roses" and "&amp;" in file paths.
    At the end of the file because Laravel does not trim a text body: a comment on top
    would leave a blank first line.
--}}
