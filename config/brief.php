<?php

return [
    /*
    | Kop instansi untuk dokumen cetak (lembar disposisi E-Arsip).
    */
    'instansi' => [
        'pemerintah' => env('BRIEF_PEMERINTAH', 'Pemerintah Kabupaten Bengkalis'),
        'nama' => env('BRIEF_INSTANSI', 'Dinas Penanaman Modal dan Pelayanan Terpadu Satu Pintu'),
        'kabupaten' => env('BRIEF_KABUPATEN', 'Bengkalis'),
        'logo' => env('BRIEF_LOGO', 'img/logo-brief.png'), // relatif terhadap public/
    ],
];
