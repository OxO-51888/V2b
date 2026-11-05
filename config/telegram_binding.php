<?php

return [
    'enabled' => (bool) env('TG_BINDING_ENABLED', false),
    'mail_enabled' => (bool) env('TG_BINDING_MAIL_ENABLED', false),
    'secret' => env('TG_BINDING_SECRET', ''),
    'publication_urls' => [
        'gm' => 'https://xn--ws-uu2cm2kf3jf1z.xn--oor32f63hs9js55d.com/',
        'nnm' => 'https://xn--4gq62f52gruni7efl8auu7a.xn--oor32f63hs9js55d.com/',
        'ovo' => 'https://ovo.xn--oor32f63hs9js55d.com/',
        'clash' => 'https://clash.xn--oor32f63hs9js55d.com/',
        'pianyi' => 'https://xn--wtq35pfyd55o.xn--oor32f63hs9js55d.com/',
        'yiyuan' => 'https://xn--4gq62f52gdss.xn--oor32f63hs9js55d.com/',
    ],
];
