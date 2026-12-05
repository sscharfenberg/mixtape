The MixTape library scan (php artisan app:update) found more of an area's files
missing than it deletes on its own — more than {!! \App\Services\Library\LibraryScanService::MASS_DELETE_MIN_ROWS !!} rows AND more than
{!! (int) round(\App\Services\Library\LibraryScanService::MASS_DELETE_MAX_SHARE * 100) !!}% of the area. Those rows were KEPT, with their plays, playlist entries,
ratings, shares and bookmarks; everything else the scan found (new, changed and
moved files) was applied as usual.

The likeliest cause is a folder under the area that is a separate mount or a
symlink and was not there when the scan ran.

Host: {!! $host !!}

Affected areas:
@foreach ($areas as $a)
  - {!! $a['area'] !!}: {!! $a['withheld'] !!} of {!! $a['rows'] !!} row(s) have no file; none deleted
@endforeach

If the files should be there, fix the mount and re-run app:update — the rows are
still where they were.
If they were removed on purpose, run: php artisan app:update --allow-mass-delete

--
Automated alert from app:update. Full detail is in storage/logs/library.log on the host.
{{--
    RAW ECHOES ON PURPOSE — {!! !!}, never {{ }}. This view is the PLAIN-TEXT body
    (App\Mail\LibraryDeletionsWithheld sends it as `new Content(text: …)`, with no HTML part),
    so there is no HTML context for anything to be injected into. {{ }} would HTML-escape
    anyway and the alert would print "&#039;" and "&amp;" where the text holds ' and &.
    At the end of the file because Laravel does not trim a text body: a comment on top
    would leave a blank first line.
--}}
