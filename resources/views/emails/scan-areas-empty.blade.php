The MixTape library scan (php artisan app:update) found one or more configured
areas EMPTY while the database still has entries for them. Pruning was SKIPPED to
avoid wiping data — this is almost always a dropped mount or a permissions
problem, not a real deletion.

Host: {!! $host !!}

Affected areas:
@foreach ($areas as $a)
  - {!! $a['area'] !!}: found 0 files; {!! $a['rows'] !!} row(s) left intact
@endforeach

Check the share/mount for these areas, then re-run app:update.

--
Automated alert from app:update. Full detail is in storage/logs/library.log on the host.
{{--
    RAW ECHOES ON PURPOSE — {!! !!}, never {{ }}. This view is the PLAIN-TEXT body
    (App\Mail\LibraryAreasEmpty sends it as `new Content(text: …)`, with no HTML part), so
    there is no HTML context for anything to be injected into. {{ }} would HTML-escape
    anyway and the alert would print "Guns N&#039; Roses" and "&amp;" in file paths.
    At the end of the file because Laravel does not trim a text body: a comment on top
    would leave a blank first line.
--}}
