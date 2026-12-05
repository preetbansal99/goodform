<?php

declare(strict_types=1);

return [
    'local' => [
        'connected_empty' => 'Burada görmek için bu Mac’te bir masaüstü uygulaması bağlayın.',
        'chatgpt_title' => 'ChatGPT planınızı Goodform’da kullanın',
        'chatgpt_description' => 'İçerik fikirleri üretmek için planınızı Brain Studio’da bağlayın.',
        'open_brain_studio' => 'Brain Studio’yu aç',
        'desktop_mcp' => 'Bu Mac’te Codex veya başka bir masaüstü MCP istemcisi kullanın. Web’deki ChatGPT erişilebilir bir sunucu gerektirir.',
    ],

    'title' => 'MCP',
    'subtitle' => 'Yapay zekâ asistanlarını bağlayın.',
    'copy' => 'Kopyala',
    'connect' => ':client bağla',
    'name_label' => 'Ad',
    'url_label' => 'Sunucu URL’si',
    'config_label' => 'Config',
    'tabs' => [
        'connected' => 'Bağlı uygulamalar',
        'connect' => 'Uygulama bağla',
    ],
    'connect_other' => 'Bağla',
    'other_hint' => 'MCP destekleyen her uygulama.',
    'other_dialog_title' => 'Goodform\'u başka bir uygulamaya bağla',
    'connected_description' => 'Giriş yaptığınız asistanlar. Artık kullanmadıklarınızın bağlantısını kesebilirsiniz.',
    'connected_empty_title' => 'Bağlı uygulama yok',
    'connected_empty' => 'Burada görmek için Claude, ChatGPT veya başka bir uygulama bağla.',
    'disconnect' => 'Bağlantıyı kes',
    'disconnect_title' => 'Uygulama bağlantısını kes',
    'disconnect_confirm' => 'Bu, uygulamayı Goodform’tan çıkarır. MCP’yi yeniden kullanmak için tekrar bağlanması gerekir.',
    'disconnected' => 'Uygulama bağlantısı kesildi.',
    'copied' => 'Kopyalandı',
    'last_used' => 'Son kullanım',
    'never' => 'Hiç',
    'connector_name' => 'Goodform',

    'authorize' => [
        'page_title' => 'Uygulamayı yetkilendir - Goodform',
        'app_title' => 'MCP\'yi yetkilendir',
        'heading' => ':client uygulamasını yetkilendir',
        'intro' => 'Bu uygulama şunları yapabilecek:',
        'intro_capability' => 'Kullanılabilir MCP işlevlerini kullanma.',
        'logged_in_as' => 'Giriş yapan hesap:',
        'workspace' => 'Çalışma alanı:',
        'workspace_scope' => 'Bu bağlantı yalnızca seçilen çalışma alanına erişir.',
        'permissions' => 'İzinler:',
        'cancel' => 'İptal',
        'approve' => 'Yetkilendir',
        'approving' => 'Yetkilendiriliyor...',
        'select_workspace' => 'Çalışma alanı seçin',
        'search_workspace' => 'Çalışma alanı ara...',
        'no_workspace_found' => 'Çalışma alanı bulunamadı',
        'scope_mcp_use' => 'MCP sunucusunu kullan',
        'error_page_title' => 'Yetkilendirme başarısız - Goodform',
        'error_title' => 'Bağlanılamadı',
        'error_body' => 'Bu yetkilendirme isteği geçersiz veya süresi dolmuş. Bu pencereyi kapatıp MCP istemcinizden yeniden bağlanmayı deneyin.',
        'error_code' => 'Hata: :error',
    ],

    'other_clients_title' => 'Diğer uygulamalar',

    'dialog' => [
        'title' => ':client ile Goodform’u bağla',
        'description' => 'Yaklaşık bir dakika sürer. Bağlandığınız anda bu sayfa güncellenir.',
        'open' => ':client uygulamasını aç',
        'steps' => [
            'claude' => [
                'paste' => 'URL’yi bağlayıcının URL alanına yapıştır',
                'add' => 'Ekle’ye, ardından Bağlan’a tıkla',
                'login' => 'Goodform’a giriş yap ve workspace’i seç',
            ],
            'chatgpt' => [
                'open' => 'ChatGPT’de Goodform’u aç ve Bağlan’a tıkla',
                'login' => 'Goodform’a giriş yap ve workspace’i seç',
            ],
            'other' => [
                'add' => 'Uygulamana özel bir MCP sunucusu ekle',
                'paste' => 'Adı ve URL’yi ya da yapılandırmayı yapıştır',
                'login' => 'Goodform’a giriş yap ve workspace’i seç',
            ],
        ],
        'waiting' => 'Yapay zekânın bağlanması bekleniyor…',
    ],
];
