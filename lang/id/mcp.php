<?php

declare(strict_types=1);

return [
    'local' => [
        'connected_empty' => 'Hubungkan aplikasi desktop di Mac ini agar muncul di sini.',
        'chatgpt_title' => 'Gunakan paket ChatGPT di Goodform',
        'chatgpt_description' => 'Hubungkan paket Anda dari Brain Studio untuk menghasilkan ide kreatif.',
        'open_brain_studio' => 'Buka Brain Studio',
        'desktop_mcp' => 'Gunakan Codex atau klien MCP desktop lain di Mac ini. ChatGPT versi web memerlukan server yang bisa dijangkau.',
    ],

    'title' => 'MCP',
    'subtitle' => 'Hubungkan asisten AI ke workspace kamu.',
    'copy' => 'Salin',
    'connect' => 'Hubungkan :client',
    'name_label' => 'Nama',
    'url_label' => 'URL server',
    'config_label' => 'Konfigurasi',
    'tabs' => [
        'connected' => 'Aplikasi terhubung',
        'connect' => 'Hubungkan aplikasi',
    ],
    'connect_other' => 'Hubungkan',
    'other_hint' => 'Aplikasi apa pun yang mendukung MCP.',
    'other_dialog_title' => 'Hubungkan Goodform ke aplikasi lain',
    'connected_description' => 'Asisten yang sudah kamu hubungkan dengan akunmu. Kamu bisa memutus yang tidak lagi kamu pakai.',
    'connected_empty_title' => 'Belum ada aplikasi terhubung',
    'connected_empty' => 'Hubungkan Claude, ChatGPT, atau aplikasi lain untuk melihatnya di sini.',
    'disconnect' => 'Putuskan koneksi',
    'disconnect_title' => 'Putuskan koneksi aplikasi',
    'disconnect_confirm' => 'Aplikasi ini akan dikeluarkan dari Goodform. Aplikasi perlu dihubungkan lagi sebelum bisa memakai MCP.',
    'disconnected' => 'Koneksi aplikasi diputus.',
    'copied' => 'Tersalin',
    'last_used' => 'Terakhir dipakai',
    'never' => 'Belum pernah',
    'connector_name' => 'Goodform',

    'authorize' => [
        'page_title' => 'Otorisasi Aplikasi - Goodform',
        'app_title' => 'Otorisasi MCP',
        'heading' => 'Otorisasi :client',
        'intro' => 'Aplikasi ini akan bisa:',
        'intro_capability' => 'Memakai fungsi MCP yang tersedia.',
        'logged_in_as' => 'Masuk sebagai:',
        'workspace' => 'Workspace:',
        'workspace_scope' => 'Koneksi ini hanya akan mengakses workspace yang dipilih.',
        'permissions' => 'Izin:',
        'cancel' => 'Batal',
        'approve' => 'Otorisasi',
        'approving' => 'Mengotorisasi...',
        'select_workspace' => 'Pilih workspace',
        'search_workspace' => 'Cari workspace...',
        'no_workspace_found' => 'Workspace tidak ditemukan',
        'scope_mcp_use' => 'Memakai server MCP',
        'error_page_title' => 'Otorisasi gagal - Goodform',
        'error_title' => 'Tidak bisa terhubung',
        'error_body' => 'Permintaan otorisasi ini tidak valid atau sudah kedaluwarsa. Tutup jendela ini dan coba hubungkan lagi dari klien MCP-mu.',
        'error_code' => 'Kesalahan: :error',
    ],

    'other_clients_title' => 'Aplikasi lain',

    'dialog' => [
        'title' => 'Hubungkan Goodform ke :client',
        'description' => 'Hanya butuh sekitar satu menit. Halaman ini langsung diperbarui begitu kamu terhubung.',
        'open' => 'Buka :client',
        'steps' => [
            'claude' => [
                'paste' => 'Tempel URL ke kolom URL di connector',
                'add' => 'Klik Add, lalu Connect',
                'login' => 'Masuk ke Goodform dan pilih workspace kamu',
            ],
            'chatgpt' => [
                'open' => 'Buka Goodform di ChatGPT dan klik Connect',
                'login' => 'Masuk ke Goodform dan pilih workspace kamu',
            ],
            'other' => [
                'add' => 'Tambahkan server MCP kustom di aplikasi kamu',
                'paste' => 'Tempel nama dan URL, atau konfigurasinya',
                'login' => 'Masuk ke Goodform dan pilih workspace kamu',
            ],
        ],
        'waiting' => 'Menunggu AI kamu terhubung…',
    ],
];
