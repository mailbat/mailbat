<?php

return [
    'meta' => ['title' => 'Tiltólista'],
    'heading' => 'Tiltólista',
    'subheading' => 'Címek és domainek, amelyekre soha nem megy levél, és amelyekről nem lehet feliratkozni: sem űrlapon, sem API-n, sem importtal, sem a feliratkozó űrlapján. A domain az aldomainjeit is tiltja. A már tárolt, tiltott című feliratkozók megtartják az állapotukat, de nem kapnak több levelet.',
    'validation' => 'Ezzel az e-mail-címmel nem lehet feliratkozni.',
    'search' => 'Keresés a tiltólistán…',
    'empty' => 'A tiltólista üres.',
    'no_results' => 'A tiltólistán semmi nem felel meg a keresésnek.',
    'kinds' => ['address' => 'Cím', 'domain' => 'Domain'],
    'columns' => ['value' => 'Cím vagy domain', 'kind' => 'Típus', 'reason' => 'Ok', 'added_at' => 'Felvéve', 'actions' => 'Műveletek'],
    'matching_subscribers' => '{0} Nincs feliratkozó|[1,*] :count feliratkozó',
    'add' => [
        'heading' => 'Felvétel a tiltólistára',
        'description' => 'Soronként egy cím (anna@example.com) vagy domain (example.com), pl. az eldobható e-mail-szolgáltatók listája. A már listán lévőket kihagyjuk.',
        'entries' => 'Címek és domainek',
        'reason' => 'Ok (nem kötelező)',
        'reason_placeholder' => 'pl. eldobható e-mail-szolgáltató',
        'submit' => 'Felvétel',
        'invalid' => 'Ezek a sorok se nem e-mail-címek, se nem domainek: :lines',
        'too_many' => 'Egyszerre legfeljebb :max tétel vehető fel.',
    ],
    'actions' => ['delete' => 'Eltávolítás'],
    'messages' => [
        'added' => '{0} Nem került fel új tétel.|[1,*] :count tétel felkerült.',
        'deleted' => 'A(z) :value lekerült a tiltólistáról.',
    ],
    'subscriber_notice' => 'Ez a cím tiltólistán van: nem kap levelet.',
];
