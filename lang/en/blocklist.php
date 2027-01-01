<?php

return [
    'meta' => ['title' => 'Blocklist'],
    'heading' => 'Blocklist',
    'subheading' => 'Addresses and domains that never get an email and cannot subscribe: not through the forms, the API, the import or the subscriber form. A domain blocks its subdomains too. Subscribers already stored with a blocked address keep their status, but get no more mail.',
    'validation' => 'This email address cannot subscribe.',
    'search' => 'Search the blocklist…',
    'empty' => 'The blocklist is empty.',
    'no_results' => 'Nothing on the blocklist matches the search.',
    'kinds' => ['address' => 'Address', 'domain' => 'Domain'],
    'columns' => ['value' => 'Address or domain', 'kind' => 'Kind', 'reason' => 'Reason', 'added_at' => 'Added', 'actions' => 'Actions'],
    'matching_subscribers' => '{0} No subscriber|{1} :count subscriber|[2,*] :count subscribers',
    'add' => [
        'heading' => 'Add to the blocklist',
        'description' => 'One address (anna@example.com) or domain (example.com) per line, e.g. a list of disposable email providers. Entries already on the list are skipped.',
        'entries' => 'Addresses and domains',
        'reason' => 'Reason (optional)',
        'reason_placeholder' => 'e.g. disposable email provider',
        'submit' => 'Add',
        'invalid' => 'These lines are neither an email address nor a domain: :lines',
        'too_many' => 'At most :max entries can be added at once.',
    ],
    'actions' => ['delete' => 'Remove'],
    'messages' => [
        'added' => '{0} Nothing new was added.|{1} :count entry was added.|[2,*] :count entries were added.',
        'deleted' => ':value was removed from the blocklist.',
    ],
    'subscriber_notice' => 'This address is on the blocklist: it gets no emails.',
];
