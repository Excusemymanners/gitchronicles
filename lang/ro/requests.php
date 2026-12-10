<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Cereri de repository-uri (serverul public)
    |--------------------------------------------------------------------------
    |
    | Mesajele formularului „Cere un repository”, ale limitelor, stările și mailurile
    | (App\Requests, App\Mail, App\Http\Controllers\RequestController).
    |
    */

    'state' => [
        'received' => 'Așteaptă calculatorul care procesează',
        'claimed' => 'Preluată',
        'processing' => 'Se procesează',
        'published' => 'Publicat',
        'failed' => 'Eșuată',
        'rejected' => 'Respinsă',
    ],

    'errors' => [
        'not_found' => 'GitHub nu are niciun repository public cu această adresă.',
        'github_unavailable' => 'GitHub nu poate fi contactat acum. Încearcă din nou peste câteva minute.',
        'fork' => 'Acest repository este un fork. Cere în schimb repository-ul original.',
        'too_large' => 'Acest repository depășește cei :limit MB pe care îi acceptă site-ul.',
        'invalid_email' => 'Introdu o adresă de email la care îți putem scrie.',
    ],

    'limits' => [
        'site' => 'Site-ul a atins limita de cereri de azi. Încearcă din nou mâine.',
        'ip' => 'Ai trimis deja numărul de cereri pe care îl poate trimite un vizitator într-o zi. Încearcă din nou mâine.',
        'email' => 'Această adresă de email a cerut deja repository-urile pe care le poate cere într-o zi. Încearcă din nou mâine.',
    ],

    'flash' => [
        'sent' => 'Cererea a fost trimisă. Ți-am scris pe email cu linkul pentru a o urmări.',
        'joined' => 'Acest repository a fost deja cerut. Te-am adăugat printre cei care vor fi anunțați când e gata.',
        'already_published' => 'Acest repository este deja publicat.',
        'rejected' => 'Cererea a fost respinsă.',
        'retried' => 'Cererea va fi încercată din nou.',
    ],

    'mail' => [
        'status_link' => 'Urmărește cererea aici: :url',

        'received' => [
            'subject' => 'Am primit cererea ta pentru :repository',
            'intro' => 'Am primit cererea ta de a documenta :repository.',
            'joined' => 'Cineva a cerut deja :repository, așa că te-am adăugat printre cei pe care îi anunțăm când e gata.',
            'waiting' => 'Repository-ul se procesează pe calculatorul propriu al proprietarului, deci începe când acel calculator e pornit. Îți scriem din nou când e publicat sau dacă eșuează.',
        ],

        'new' => [
            'subject' => 'Cerere nouă de repository: :repository',
            'intro' => 'Cerere nouă de repository: :repository, de la :email.',
            'note' => 'Notă: :note',
            'admin' => 'Toate cererile: :url',
        ],

        'finished' => [
            'subject_published' => ':repository este gata',
            'subject_failed' => 'Nu am putut documenta :repository',
            'subject_rejected' => 'Cererea ta pentru :repository a fost refuzată',
            'published' => ':repository este documentat și publicat.',
            'open' => 'Deschide-l aici: :url',
            'failed' => 'Nu am putut documenta :repository.',
            'rejected' => 'Cererea ta pentru :repository a fost refuzată.',
            'reason' => 'Motiv: :reason',
        ],

        'ready' => [
            'preheader' => ':repository e documentat și te așteaptă.',
            'badge' => 'Gata',
            'heading' => 'Repo-ul tău e gata',
            'intro' => 'Am terminat de citit și documentat repository-ul. Istoria, arhitectura și diagramele lui te așteaptă.',
            'button' => 'Deschide repo-ul',
            'fallback' => 'Dacă butonul nu merge, copiază linkul în browser:',
            'footer' => 'Primești acest mail pentru că ai cerut documentarea acestui repository pe GitChronicle.',
        ],

        'owner_finished' => [
            'subject_published' => 'Publicat: :repository',
            'subject_failed' => 'Eșuat: :repository',
            'published' => ':repository a fost procesat și publicat pe serverul public.',
            'failed' => ':repository a eșuat.',
        ],
    ],

    'admin' => [
        'reject_default' => 'Proprietarul a refuzat această cerere.',
    ],

];
