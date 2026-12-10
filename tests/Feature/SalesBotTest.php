<?php

use App\Jobs\ProcessWaInbound;
use App\Models\AdLead;
use App\Models\SubscriptionPlan;
use App\Models\User;
use App\Models\WaBotSetting;
use App\Models\WaContact;
use App\Models\WaMessage;
use App\Services\SalesBot\BusinessKnowledge;
use App\Services\SalesBot\SalesBotBrain;
use App\Services\SalesBot\TopicFilter;
use App\Support\AdLeadQualifier;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(function () {
    config([
        'whatsapp.base_url' => 'https://gateway.test',
        'whatsapp.token' => null,
        'ai.default_provider' => 'openai',
        'ai.providers.openai.base_url' => 'https://ai.test/v1',
        'ai.providers.openai.api_key' => 'kunci-uji',
    ]);
});

/** Provider AI membalas $jawaban; gateway menerima semua kiriman. */
function palsukanBot(string|array $jawaban = 'Halo Kak, boleh tahu usahanya jualan apa?'): void
{
    // Jawaban dibaca saat permintaan datang, supaya bisa diganti di tengah tes.
    $GLOBALS['jawabanBot'] = $jawaban;

    Http::fake([
        'ai.test/*' => function () {
            // Deretan jawaban dipakai berurutan; satu jawaban dipakai terus.
            $jawaban = array_is_list((array) $GLOBALS['jawabanBot']) && is_array($GLOBALS['jawabanBot']) ? array_shift($GLOBALS['jawabanBot']) : $GLOBALS['jawabanBot'];
            [$isi, $selesai] = is_array($jawaban) ? $jawaban : [$jawaban, 'stop'];

            return Http::response(['choices' => [['message' => ['role' => 'assistant', 'content' => $isi], 'finish_reason' => $selesai]]]);
        },
        'gateway.test/*' => Http::response(['ok' => true]),
    ]);
}

function nyalakanBot(array $ubah = []): WaBotSetting
{
    $setting = WaBotSetting::current();
    // Kebanyakan tes memakai nomor yang belum dikenal, jadi cakupannya dibuka kecuali diminta lain.
    $setting->update(array_merge(['enabled' => true, 'reply_scope' => 'all'], $ubah));

    return $setting;
}

function kirimWebhook(array $payload, ?string $kunci = null)
{
    return test()->postJson('/api/webhooks/whatsapp/'.($kunci ?? WaBotSetting::current()->webhook_secret), $payload);
}

function leadSerius(array $ubah = []): AdLead
{
    return AdLead::create(array_merge([
        'name' => 'Ibu Rahma',
        'business_name' => 'Toko Berkah',
        'whatsapp' => '6281234567890',
        'city' => 'Makassar',
        'business_type' => 'retail',
        'business_status' => 'running',
        'daily_transactions' => '20to50',
        'start_timeline' => 'this_week',
        'score' => 80,
        'tier' => AdLeadQualifier::TIER_HOT,
        'status' => 'new',
    ], $ubah));
}

function superAdminBot(): User
{
    return User::factory()->create(['is_super_admin' => true, 'role' => 'admin', 'email_verified_at' => now()]);
}

/** Pesan yang dikirim ke gateway WhatsApp. */
function kirimanGateway(): array
{
    return Http::recorded(fn ($request) => str_contains($request->url(), 'gateway.test'))
        ->map(fn ($pair) => $pair[0]['message'])
        ->values()
        ->all();
}

it('menolak webhook dengan kunci yang salah', function () {
    kirimWebhook(['from' => '6281234567890', 'message' => 'halo'], 'kunci-salah')->assertNotFound();

    expect(WaContact::count())->toBe(0);
});

it('mencatat chat masuk dan membalasnya lewat gateway', function () {
    palsukanBot("Halo Kak Rahma 👋\n\nBoleh tahu sekarang nyatat penjualannya pakai apa?");
    nyalakanBot();
    leadSerius();

    kirimWebhook(['from' => '6281234567890@s.whatsapp.net', 'message' => 'kak ini aplikasinya bayar ga?', 'id' => 'ABC1', 'pushName' => 'Rahma'])
        ->assertOk();

    $contact = WaContact::sole();

    expect($contact->phone)->toBe('6281234567890')
        ->and($contact->ad_lead_id)->not->toBeNull()
        ->and($contact->messages()->where('direction', 'in')->count())->toBe(1)
        // Dua paragraf = dua gelembung chat.
        ->and($contact->messages()->where('sender', 'bot')->pluck('body')->all())->toBe(['Halo Kak Rahma 👋', 'Boleh tahu sekarang nyatat penjualannya pakai apa?'])
        ->and(kirimanGateway())->toHaveCount(2);

    // Data lead ikut menjadi konteks AI.
    Http::assertSent(fn ($request) => str_contains($request->url(), 'ai.test')
        && str_contains($request['messages'][0]['content'], 'Toko Berkah'));
});

it('tidak membalas selama bot dimatikan, tetapi chat tetap tercatat', function () {
    palsukanBot();
    WaBotSetting::current()->update(['reply_scope' => 'all']);
    Queue::fake();

    kirimWebhook(['from' => '6281234567890', 'message' => 'halo'])->assertOk();

    expect(WaMessage::count())->toBe(1);
    Queue::assertNothingPushed();
});

it('mengabaikan chat grup dan kiriman ganda', function () {
    palsukanBot();
    nyalakanBot();
    Queue::fake();

    kirimWebhook(['from' => '120363000000000000@g.us', 'message' => 'halo grup'])->assertOk();
    kirimWebhook(['from' => '6281234567890', 'message' => 'halo', 'isGroup' => true])->assertOk();
    kirimWebhook(['from' => '6281234567890', 'message' => 'halo', 'id' => 'SAMA'])->assertOk();
    kirimWebhook(['from' => '6281234567890', 'message' => 'halo', 'id' => 'SAMA'])->assertOk();

    expect(WaMessage::count())->toBe(1);
    Queue::assertPushed(ProcessWaInbound::class, 1);
});

it('menyerahkan ke admin saat AI memberi tanda, lalu berhenti membalas', function () {
    palsukanBot("Saya tanyakan dulu ke tim ya Kak.\n\n".SalesBotBrain::HANDOVER);
    nyalakanBot(['notify_number' => '6289999999999']);

    kirimWebhook(['from' => '6281234567890', 'message' => 'saya sudah transfer tapi belum aktif'])->assertOk();

    $contact = WaContact::where('phone', '6281234567890')->sole();
    $kiriman = kirimanGateway();

    expect($contact->needs_human)->toBeTrue()
        ->and($contact->messages()->where('sender', 'bot')->sole()->body)->toBe('Saya tanyakan dulu ke tim ya Kak.')
        // Tanda internal tidak pernah sampai ke orangnya; admin dikabari.
        ->and(implode(' ', $kiriman))->not->toContain(SalesBotBrain::HANDOVER)
        ->and($kiriman)->toHaveCount(2)
        ->and($kiriman[1])->toContain('butuh bantuan admin');

    Queue::fake();
    kirimWebhook(['from' => '6281234567890', 'message' => 'halo?'])->assertOk();
    Queue::assertNothingPushed();
});

it('mencatat balasan admin dari HP dan menjeda bot, tanpa terkecoh pantulan kiriman bot', function () {
    palsukanBot('Siap Kak, saya bantu ya.');
    nyalakanBot();

    kirimWebhook(['from' => '6281234567890', 'message' => 'halo'])->assertOk();
    $contact = WaContact::sole();

    // Gateway memantulkan kiriman bot sebagai pesan "dari saya".
    kirimWebhook(['chat' => '6281234567890@s.whatsapp.net', 'fromMe' => true, 'message' => 'Siap Kak, saya bantu ya.'])->assertOk();
    expect($contact->fresh()->botIsPaused())->toBeFalse()
        ->and($contact->messages()->where('direction', 'out')->count())->toBe(1);

    // Admin mengetik sendiri dari HP.
    kirimWebhook(['chat' => '6281234567890@s.whatsapp.net', 'fromMe' => true, 'message' => 'Kak, saya Aisyah dari tim ya'])->assertOk();

    $contact->refresh();
    expect($contact->botIsPaused())->toBeTrue()
        ->and($contact->messages()->where('sender', 'admin')->sole()->body)->toBe('Kak, saya Aisyah dari tim ya');
});

it('menandai permintaan berhenti dan tidak pernah mem-follow-up kontak itu', function () {
    palsukanBot('Baik Kak, kami tidak akan mengirim pesan lagi.');
    nyalakanBot(['followup_enabled' => true]);

    kirimWebhook(['from' => '6281234567890', 'message' => 'stop jangan wa saya lagi'])->assertOk();

    $contact = WaContact::sole();
    expect($contact->hasOptedOut())->toBeTrue();

    $this->travelTo(now()->setTimezone('Asia/Jakarta')->setTime(10, 0));
    $contact->forceFill(['last_outbound_at' => now()->subDays(10), 'last_inbound_at' => now()->subDays(11)])->save();
    $terkirim = count(kirimanGateway());

    $this->artisan('salesbot:follow-up')->assertSuccessful();

    expect(kirimanGateway())->toHaveCount($terkirim);
});

it('menyapa lead iklan baru sekali saja dan menandainya sudah dihubungi', function () {
    $this->travelTo(now()->setTimezone('Asia/Jakarta')->setTime(10, 0));
    palsukanBot('Halo Kak Rahma, saya Nisa dari Kasir UMKM. Toko Berkah jualan apa saja Kak?');
    nyalakanBot(['lead_outreach_enabled' => true]);
    $lead = leadSerius();
    leadSerius(['whatsapp' => '6285555555555', 'tier' => AdLeadQualifier::TIER_COLD, 'name' => 'Pak Dingin']);
    AdLead::query()->update(['created_at' => now()->subHour()]);

    $this->artisan('salesbot:follow-up')->assertSuccessful();
    $this->artisan('salesbot:follow-up')->assertSuccessful();

    $contact = WaContact::where('phone', '6281234567890')->sole();

    expect(kirimanGateway())->toHaveCount(1)
        ->and($contact->messages()->sole()->kind)->toBe('outreach')
        ->and($lead->fresh()->status)->toBe('contacted')
        // Lead yang belum siap tidak disapa.
        ->and(WaContact::where('phone', '6285555555555')->exists())->toBeFalse();
});

it('mem-follow-up chat yang menggantung sesuai jeda, dan berhenti saat AI menilai tidak pantas', function () {
    $this->travelTo(now()->setTimezone('Asia/Jakarta')->setTime(10, 0));
    palsukanBot('Kak, kemarin sempat tanya soal stok. Mau saya kirimkan cara ceknya?');
    nyalakanBot(['followup_enabled' => true, 'followup_hours' => [24, 72]]);

    $contact = WaContact::forPhone('6281234567890', 'Rahma');
    $contact->record('in', 'contact', 'bisa cek stok ga?');
    $contact->record('out', 'bot', 'Bisa Kak, stoknya terpotong otomatis tiap transaksi.');

    // Baru 10 jam: belum waktunya.
    $contact->forceFill(['last_inbound_at' => now()->subHours(30), 'last_outbound_at' => now()->subHours(10)])->save();
    $this->artisan('salesbot:follow-up')->assertSuccessful();
    expect($contact->fresh()->followup_count)->toBe(0);

    // Lewat 24 jam: follow-up pertama terkirim.
    $contact->forceFill(['last_outbound_at' => now()->subHours(25)])->save();
    $this->artisan('salesbot:follow-up')->assertSuccessful();

    $contact->refresh();
    expect($contact->followup_count)->toBe(1)
        ->and($contact->messages()->where('kind', 'followup')->count())->toBe(1);

    // Follow-up kedua baru boleh setelah 72 jam.
    $this->artisan('salesbot:follow-up')->assertSuccessful();
    expect($contact->fresh()->followup_count)->toBe(1);

    // AI menilai tidak pantas: rangkaian dihentikan tanpa mengirim apa pun.
    palsukanBot(SalesBotBrain::SKIP);
    $contact->forceFill(['last_inbound_at' => now()->subHours(100), 'last_outbound_at' => now()->subHours(80)])->save();
    $this->artisan('salesbot:follow-up')->assertSuccessful();

    expect($contact->fresh()->followup_count)->toBe(2)
        ->and($contact->messages()->where('kind', 'followup')->count())->toBe(1);
});

it('tidak mengirim follow-up di luar jam aktif', function () {
    palsukanBot();
    nyalakanBot(['followup_enabled' => true]);

    $this->travelTo(now()->setTimezone('Asia/Jakarta')->setTime(23, 0));
    $contact = WaContact::forPhone('6281234567890');
    $contact->record('out', 'bot', 'Halo Kak');
    $contact->forceFill(['last_outbound_at' => now()->subDays(3)])->save();

    $this->artisan('salesbot:follow-up')->assertSuccessful();

    expect(kirimanGateway())->toBeEmpty();
});

it('mengubah format Markdown ke format WhatsApp dan membatasi jumlah gelembung', function () {
    $reply = SalesBotBrain::parse("## Halo Kak\n\nIni pembuka.\n- satu\n* dua\n\ntiga\n\nempat\n\nlima");

    expect($reply->bubbles)->toBe(['*Halo Kak*', "Ini pembuka.\n• satu\n• dua", "tiga\n\nempat\n\nlima"])
        ->and($reply->handover)->toBeFalse()
        ->and(SalesBotBrain::parse('Paketnya **GrowUp** Kak.')->bubbles)->toBe(['Paketnya *GrowUp* Kak.']);
});

it('menjaga jawaban berpoin tetap satu gelembung: kalimat pembuka lalu kelompok poin', function () {
    $jawaban = "Paket berbayarnya namanya GrowUp, Kak.\n\n"
        ."**Harga**\n- Rp99.000 per bulan\n- Rp1.188.000 per tahun\n\n"
        ."*Yang didapat*\n• Produk, pelanggan, dan transaksi tanpa batas\n• 1 outlet, tambah outlet Rp85.000 per bulan\n\n"
        ."*Fitur*\n• Varian dan opsi produk\n• Split nota\n\n"
        ."*Dibanding Starter*\n• Starter gratis tanpa batas waktu\n• Maksimal 30 produk dan 50 pelanggan\n\n"
        .'Mau dicoba dulu, Kak?';

    $reply = SalesBotBrain::parse($jawaban);

    expect($reply->bubbles)->toHaveCount(2)
        ->and($reply->bubbles[0])->toStartWith("Paket berbayarnya namanya GrowUp, Kak.\n\n*Harga*\n• Rp99.000 per bulan\n• Rp1.188.000 per tahun\n\n*Yang didapat*\n")
        ->and($reply->bubbles[0])->toEndWith("*Dibanding Starter*\n• Starter gratis tanpa batas waktu\n• Maksimal 30 produk dan 50 pelanggan")
        ->and($reply->bubbles[1])->toBe('Mau dicoba dulu, Kak?');

    // Perbandingan paket: tiap paket dibuka kalimat biasa, jadi tetap satu gelembung per paket.
    $banding = SalesBotBrain::parse("Paket Starter: gratis.\n• Maksimal 30 produk\n\nPaket GrowUp: Rp99.000 per bulan.\n• Produk tanpa batas");

    expect($banding->bubbles)->toBe(["Paket Starter: gratis.\n• Maksimal 30 produk", "Paket GrowUp: Rp99.000 per bulan.\n• Produk tanpa batas"]);
});

it('mengirim jawaban berpoin ke WhatsApp tanpa membuang poinnya', function () {
    paketUji();
    nyalakanBot();

    palsukanBot("GrowUp Rp99.000 per bulan, Kak.\n\n*Batas*\n- Produk tanpa batas\n- 1 outlet");
    kirimWebhook(['from' => '6281234567890', 'message' => 'paket berbayarnya apa?'])->assertOk();

    expect(kirimanGateway())->toBe(["GrowUp Rp99.000 per bulan, Kak.\n\n*Batas*\n• Produk tanpa batas\n• 1 outlet"]);
});

it('meminta bot menulis info produk berpoin, obrolan biasa tetap kalimat', function () {
    $prompt = app(SalesBotBrain::class)->systemPrompt(WaBotSetting::current());

    expect($prompt)
        ->toContain('FORMAT JAWABAN BERISI INFO')
        ->toContain('*Harga*, *Yang didapat*')
        ->toContain('diawali "• "')
        ->toContain('Obrolan biasa (sapaan, menanggapi cerita, menggali kebutuhan) ditulis dengan kalimat biasa')
        ->not->toContain('Jangan pakai daftar bernomor, bullet');
});

it('mengizinkan admin membalas manual, menjeda bot, dan mengaktifkannya lagi', function () {
    palsukanBot();
    nyalakanBot();
    $contact = WaContact::forPhone('6281234567890', 'Rahma');
    $contact->record('in', 'contact', 'halo');
    $contact->forceFill(['needs_human' => true])->save();

    $this->actingAs(superAdminBot())
        ->post("/superadmin/sales-bot/contacts/{$contact->id}/send", ['body' => 'Halo Kak, saya bantu ya'])
        ->assertRedirect();

    $contact->refresh();
    expect(kirimanGateway())->toBe(['Halo Kak, saya bantu ya'])
        ->and($contact->needs_human)->toBeFalse()
        ->and($contact->botIsPaused())->toBeTrue();

    $this->patch("/superadmin/sales-bot/contacts/{$contact->id}", ['resume_bot' => true])->assertRedirect();
    expect($contact->fresh()->botIsPaused())->toBeFalse();
});

it('menampilkan inbox hanya untuk super admin dan menyimpan pengaturan', function () {
    $this->actingAs(User::factory()->create(['email_verified_at' => now()]))
        ->get('/superadmin/sales-bot')
        ->assertForbidden();

    $this->actingAs(superAdminBot());

    $this->get('/superadmin/sales-bot')
        ->assertOk()
        ->assertInertia(fn ($page) => $page->component('SuperAdmin/SalesBot/Index')->where('settings.enabled', false));

    $this->put('/superadmin/sales-bot/settings', [
        'enabled' => true,
        'reply_scope' => 'known',
        'lead_outreach_enabled' => true,
        'store_outreach_enabled' => false,
        'followup_enabled' => true,
        'agent_name' => 'Nisa',
        'style' => 'Santai',
        'knowledge' => 'Bisa cetak struk bluetooth.',
        'setup_help_enabled' => true,
        'setup_help_text' => null,
        'followup_hours' => '12, 48',
        'active_start' => 9,
        'active_end' => 19,
        'daily_followup_limit' => 20,
        'notify_number' => '0812-0000-1111',
    ])->assertRedirect()->assertSessionHasNoErrors();

    $setting = WaBotSetting::current();
    expect($setting->enabled)->toBeTrue()
        ->and($setting->followupSchedule())->toBe([12, 48])
        ->and($setting->notify_number)->toBe('6281200001111');
});

it('menjawab uji coba dari panel tanpa mengirim ke WhatsApp', function () {
    palsukanBot('Gratis kok Kak untuk mulai.');

    $this->actingAs(superAdminBot())
        ->postJson('/superadmin/sales-bot/simulate', ['history' => [['role' => 'user', 'content' => 'bayar ga kak?']]])
        ->assertOk()
        ->assertJson(['bubbles' => ['Gratis kok Kak untuk mulai.'], 'handover' => false]);

    expect(kirimanGateway())->toBeEmpty()
        ->and(WaMessage::count())->toBe(0);
});

it('menerima payload gateway bawaan, termasuk kontak yang nomornya disembunyikan WhatsApp', function () {
    palsukanBot('Halo Kak, ada yang bisa dibantu?');
    nyalakanBot();

    // Nomor diketahui: gateway mengirim "phone" dan alamat balasan di "chat".
    kirimWebhook(['id' => 'G1', 'fromMe' => false, 'isGroup' => false, 'chat' => '6281234567890@s.whatsapp.net', 'phone' => '6281234567890', 'pushName' => 'Rahma', 'type' => 'text', 'message' => 'halo'])
        ->assertOk();

    // Nomor disembunyikan: hanya alamat @lid.
    kirimWebhook(['id' => 'G2', 'fromMe' => false, 'isGroup' => false, 'chat' => '99887766554433@lid', 'phone' => null, 'pushName' => 'Budi', 'type' => 'text', 'message' => 'kak mau tanya'])
        ->assertOk();

    $biasa = WaContact::where('phone', '6281234567890')->sole();
    $tersembunyi = WaContact::where('phone', 'lid99887766554433')->sole();

    expect($biasa->address())->toBe('6281234567890@s.whatsapp.net')
        ->and($tersembunyi->hasHiddenNumber())->toBeTrue()
        ->and($tersembunyi->displayName())->toBe('Budi')
        // Balasan untuk kontak tersembunyi dikirim ke alamat @lid-nya.
        ->and($tersembunyi->address())->toBe('99887766554433@lid');

    Http::assertSent(fn ($request) => str_contains($request->url(), 'gateway.test') && $request['to'] === '99887766554433@lid');
});

it('mencatat kiriman gambar tanpa teks sebagai penanda', function () {
    palsukanBot('Gambarnya sudah saya terima Kak.');
    nyalakanBot();

    kirimWebhook(['id' => 'G3', 'chat' => '6281234567890@s.whatsapp.net', 'phone' => '6281234567890', 'type' => 'image', 'message' => ''])->assertOk();

    expect(WaContact::sole()->messages()->where('direction', 'in')->sole()->body)->toBe('[mengirim gambar/berkas]');
});

it('menampilkan status sambungan dan QR dari gateway hanya untuk super admin', function () {
    Http::fake([
        'gateway.test/api/state' => Http::response(['ok' => true, 'status' => 'qr', 'qr' => 'data:image/png;base64,AAAA', 'phone' => null, 'webhook_set' => true]),
    ]);

    $this->actingAs(User::factory()->create(['email_verified_at' => now()]))
        ->getJson('/superadmin/sales-bot/whatsapp')
        ->assertForbidden();

    $this->actingAs(superAdminBot())
        ->getJson('/superadmin/sales-bot/whatsapp')
        ->assertOk()
        ->assertJson(['reachable' => true, 'status' => 'qr', 'qr' => 'data:image/png;base64,AAAA', 'webhook_set' => true, 'error' => null]);
});

it('mengirim alamat webhook bot saat menautkan, dan bisa memutuskan tautan', function () {
    config(['whatsapp.token' => 'kunci-gateway-uji']);
    Http::fake([
        'gateway.test/api/connect' => Http::response(['ok' => true, 'status' => 'qr', 'qr' => 'data:image/png;base64,BBBB']),
        'gateway.test/api/logout' => Http::response(['ok' => true, 'status' => 'disconnected', 'qr' => null]),
    ]);

    $this->actingAs(superAdminBot());

    $this->postJson('/superadmin/sales-bot/whatsapp/connect')->assertOk()->assertJson(['status' => 'qr']);

    Http::assertSent(fn ($request) => $request->url() === 'https://gateway.test/api/connect'
        && $request->hasHeader('Authorization', 'Bearer kunci-gateway-uji')
        && str_ends_with($request['webhook_url'], '/api/webhooks/whatsapp/'.WaBotSetting::current()->webhook_secret));

    $this->postJson('/superadmin/sales-bot/whatsapp/logout')->assertOk()->assertJson(['status' => 'disconnected']);
});

it('memberi pesan yang jelas saat gateway mati atau kuncinya salah', function () {
    Http::fake(['gateway.test/api/state' => Http::response(['ok' => false], 401)]);

    $this->actingAs(superAdminBot())
        ->getJson('/superadmin/sales-bot/whatsapp')
        ->assertOk()
        ->assertJson(['reachable' => false])
        ->assertJsonPath('error', 'Kunci gateway ditolak. Samakan WHATSAPP_TOKEN dengan GATEWAY_API_KEY.');
});

it('mengenali akar gateway dari alamat kirim lama yang berakhiran /send', function () {
    config(['whatsapp.base_url' => 'https://gateway.test/send']);
    Http::fake(['gateway.test/api/state' => Http::response(['ok' => true, 'status' => 'connected', 'phone' => '628111'])]);

    $this->actingAs(superAdminBot())
        ->getJson('/superadmin/sales-bot/whatsapp')
        ->assertOk()
        ->assertJson(['reachable' => true, 'status' => 'connected', 'phone' => '628111']);

    Http::assertSent(fn ($request) => $request->url() === 'https://gateway.test/api/state');
});

function paketUji(): void
{
    $fiturGrowUp = ['Kelola Produk (SKU) Tanpa Batas', 'Varian Produk', 'Shift Kasir', 'Laporan Laba Rugi', 'Export Laporan Excel', 'Barcode Scanner', 'Split Nota', 'Opsi Produk', 'Promo Tanpa Batas', 'Struk Print', 'Laporan Shift Kasir', 'Pre-order pelanggan', 'Antrian dapur / kitchen (mode F&B)'];

    SubscriptionPlan::create(['name' => 'Starter', 'slug' => 'starter', 'price' => 0, 'duration_days' => 0, 'billing_cycle' => 'monthly', 'max_products' => 30, 'max_customers' => 50, 'max_stores' => 1, 'is_active' => true, 'sort_order' => 1, 'features' => ['Hingga 30 produk', 'Kasir (POS) & cetak struk']]);
    SubscriptionPlan::create(['name' => 'Starter (tahunan)', 'slug' => 'starter-tahunan', 'price' => 0, 'duration_days' => 0, 'billing_cycle' => 'yearly', 'max_products' => 30, 'max_customers' => 50, 'max_stores' => 1, 'is_active' => true, 'sort_order' => 2, 'features' => ['Hingga 30 produk']]);
    SubscriptionPlan::create(['name' => 'GrowUp', 'slug' => 'bisnis', 'price' => 99000, 'duration_days' => 30, 'billing_cycle' => 'monthly', 'max_stores' => 1, 'is_active' => true, 'sort_order' => 3, 'features' => $fiturGrowUp]);
    SubscriptionPlan::create(['name' => 'GrowUp (tahunan)', 'slug' => 'bisnis-tahunan', 'price' => 990000, 'duration_days' => 365, 'billing_cycle' => 'yearly', 'max_stores' => 1, 'is_active' => true, 'sort_order' => 4, 'features' => $fiturGrowUp]);
    SubscriptionPlan::create(['name' => 'Promo lama', 'slug' => 'promo-lama', 'price' => 5000, 'duration_days' => 30, 'billing_cycle' => 'monthly', 'is_active' => false, 'sort_order' => 5, 'features' => []]);
}

it('memberi bot fakta paket yang lengkap: harga per siklus, batas, dan semua fitur', function () {
    paketUji();

    $prompt = app(SalesBotBrain::class)->systemPrompt(WaBotSetting::current());

    expect($prompt)
        ->toContain('Paket Starter: gratis, tanpa batas masa aktif.')
        ->toContain('Batas: maksimal 30 produk, maksimal 50 pelanggan, 1 outlet.')
        // Bulanan dan tahunan adalah satu paket dengan dua harga, bukan dua paket.
        ->toContain('Paket GrowUp: Rp99.000 per bulan, atau Rp990.000 per tahun.')
        ->toContain('Batas: produk tanpa batas, pelanggan tanpa batas, 1 outlet.')
        // Fitur tidak dipotong: yang ke-13 pun ikut.
        ->toContain('Antrian dapur / kitchen (mode F&B)')
        ->toContain('Modul yang hanya bisa dipakai di paket berbayar:')
        ->not->toContain('(tahunan)')
        ->not->toContain('Promo lama');
});

it('mengenali angka yang tidak ada di sumber', function () {
    $sumber = 'Paket Starter: gratis. Batas: maksimal 30 produk. Paket GrowUp: Rp99.000 per bulan, atau Rp990.000 per tahun.';

    expect(SalesBotBrain::unsupportedNumbers('Gratis sampai 30 produk, GrowUp 99 ribu sebulan atau 990rb setahun, 1 outlet.', $sumber))->toBe([])
        ->and(SalesBotBrain::unsupportedNumbers('Gratis cuma sampai 50 produk, GrowUp Rp75.000.', $sumber))->toBe(['50', '75000']);
});

it('meminta AI menulis ulang bila menyebut angka karangan, dan menyerahkan ke admin bila tetap salah', function () {
    paketUji();
    nyalakanBot();

    // Jawaban pertama mengarang harga; yang kedua sudah benar.
    palsukanBot(['GrowUp cuma Rp45.000 per bulan Kak.', 'GrowUp Rp99.000 per bulan Kak.']);
    kirimWebhook(['from' => '6281234567890', 'message' => 'harganya berapa?'])->assertOk();

    expect(kirimanGateway())->toBe(['GrowUp Rp99.000 per bulan Kak.']);

    // Dua kali mengarang: orangnya diberi tahu akan dicek, percakapan diserahkan ke admin.
    palsukanBot(['Diskon 70% Kak.', 'Diskon 65% Kak.']);
    kirimWebhook(['from' => '6285550001111', 'message' => 'ada diskon?'])->assertOk();

    $kontak = WaContact::where('phone', '6285550001111')->sole();

    expect($kontak->needs_human)->toBeTrue()
        ->and($kontak->messages()->where('sender', 'bot')->sole()->body)->toBe('Sebentar ya Kak, saya pastikan dulu ke tim supaya infonya tepat.');
});

it('mengulang jawaban yang terpotong batas token dan tidak mengirim kalimat menggantung', function () {
    nyalakanBot();

    palsukanBot([['Paket gratis sudah bisa catat pesanan, cetak', 'length'], 'Paket gratis sudah bisa catat pesanan dan cetak struk.']);
    kirimWebhook(['from' => '6281234567890', 'message' => 'gratisnya dapat apa?'])->assertOk();

    expect(kirimanGateway())->toBe(['Paket gratis sudah bisa catat pesanan dan cetak struk.'])
        ->and(SalesBotBrain::dropUnfinishedSentence('Bisa Kak. Di situ sudah bisa catat pesanan, cetak'))->toBe('Bisa Kak.')
        ->and(SalesBotBrain::dropUnfinishedSentence('Bisa Kak, langsung daftar saja.'))->toBe('Bisa Kak, langsung daftar saja.')
        // Titik ribuan bukan akhir kalimat.
        ->and(SalesBotBrain::dropUnfinishedSentence('Harganya Kak. GrowUp Rp99.000 per bul'))->toBe('Harganya Kak.')
        // Daftar poin: hanya poin yang terpotong yang dibuang, judul yang jadi kosong ikut dibuang.
        ->and(SalesBotBrain::dropUnfinishedSentence("Ini paketnya, Kak.\n\n*Harga*\n• Rp99.000 per bulan\n\n*Fitur*\n• Spl"))
        ->toBe("Ini paketnya, Kak.\n\n*Harga*\n• Rp99.000 per bulan");
});

it('membekali bot dengan panduan memahami kebutuhan dan layanan bantu setup yang bisa dimatikan', function () {
    $setting = WaBotSetting::current();
    $brain = app(SalesBotBrain::class);

    expect($brain->systemPrompt($setting))
        ->toContain('MEMAHAMI KEBUTUHAN')
        ->toContain('BANTU SETUP (layanan tim, boleh kamu tawarkan)')
        ->toContain('foto menu, foto daftar harga, catatan tulisan tangan, atau file Excel')
        ->toContain('Video tutorial langkah demi langkah:');

    // Admin menulis sendiri layanan yang sanggup dikerjakan timnya.
    $setting->update(['setup_help_text' => 'Kami bantu input sampai 100 produk pertama.']);
    expect($brain->systemPrompt($setting))->toContain('Kami bantu input sampai 100 produk pertama.')->not->toContain('catatan tulisan tangan');

    // Dimatikan: bot tetap memahami kebutuhan, tetapi tidak menjanjikan bantuan tim.
    $setting->update(['setup_help_enabled' => false]);
    expect($brain->systemPrompt($setting))->toContain('MEMAHAMI KEBUTUHAN')->not->toContain('BANTU SETUP');
});

it('memberi tahu bot tahap pemakaian pemilik toko yang nomornya terdaftar', function () {
    $toko = App\Models\Store::query()->create(['name' => 'Kopi Senja', 'slug' => 'kopi-senja-'.uniqid(), 'is_active' => true]);
    User::factory()->create(['store_id' => $toko->id, 'role' => 'owner', 'phone' => '081234567890', 'name' => 'Rahma']);

    $terdaftar = WaContact::forPhone('6281234567890');
    $baru = WaContact::forPhone('6285550001111');
    $brain = app(SalesBotBrain::class);

    expect($terdaftar->user_id)->not->toBeNull()
        ->and($brain->systemPrompt(WaBotSetting::current(), $terdaftar))->toContain('TAHAP: sudah daftar, produk belum diisi sama sekali.')
        ->and($brain->systemPrompt(WaBotSetting::current(), $baru))->toContain('TAHAP: belum daftar');
});

it('menyerahkan ke admin beserta ringkasan kebutuhan, yang tidak pernah terkirim ke orangnya', function () {
    palsukanBot("Siap Kak, kirim saja foto menunya ke sini ya. Nanti tim kami yang inputkan dan kabari lewat chat ini.\n\n[[ADMIN: minta dibantu input produk, coffee shop, akan kirim foto menu]]");
    nyalakanBot(['notify_number' => '6289999999999']);

    kirimWebhook(['from' => '6281234567890', 'message' => 'boleh kak, tolong inputkan menunya'])->assertOk();

    $kontak = WaContact::where('phone', '6281234567890')->sole();
    $kiriman = kirimanGateway();

    expect($kontak->needs_human)->toBeTrue()
        ->and($kontak->handover_note)->toBe('minta dibantu input produk, coffee shop, akan kirim foto menu')
        // Ke orangnya hanya kalimat bot; ringkasan hanya sampai ke admin.
        ->and($kiriman[0])->toBe('Siap Kak, kirim saja foto menunya ke sini ya. Nanti tim kami yang inputkan dan kabari lewat chat ini.')
        ->and($kiriman[0])->not->toContain('ADMIN')
        ->and($kiriman[1])->toContain('Kebutuhan: minta dibantu input produk, coffee shop, akan kirim foto menu');

    // Begitu admin menjawab, catatan itu selesai tugasnya.
    $this->actingAs(superAdminBot())
        ->post("/superadmin/sales-bot/contacts/{$kontak->id}/send", ['body' => 'Baik Kak, kami kerjakan ya'])
        ->assertRedirect();

    expect($kontak->fresh()->handover_note)->toBeNull();
});

/** Toko beserta pemiliknya; $umurJam = sudah berapa jam terdaftar. */
function tokoBaru(string $nama, ?string $telepon, int $umurJam, array $ubahPemilik = []): App\Models\Store
{
    $toko = App\Models\Store::query()->create(['name' => $nama, 'slug' => Illuminate\Support\Str::slug($nama).'-'.uniqid(), 'is_active' => true]);
    $pemilik = User::factory()->create(array_merge(['store_id' => $toko->id, 'role' => 'owner', 'phone' => $telepon, 'name' => 'Pemilik '.$nama], $ubahPemilik));
    $toko->members()->attach($pemilik->id, ['role' => 'owner']);

    $waktu = now()->subHours($umurJam);
    App\Models\Store::query()->whereKey($toko->id)->update(['created_at' => $waktu]);

    if (! array_key_exists('created_at', $ubahPemilik)) {
        User::query()->whereKey($pemilik->id)->update(['created_at' => $waktu]);
    }

    return $toko->fresh();
}

it('menyapa hanya toko baru yang punya nomor WhatsApp dan produknya masih kosong, satu kali', function () {
    $this->travelTo(now()->setTimezone('Asia/Jakarta')->setTime(10, 0));
    palsukanBot("Halo Kak, saya Nisa dari tim Kasir UMKM. Terima kasih sudah mendaftarkan Kopi Senja 🙏\n\nSaya lihat produknya belum diisi. Mau kami bantu inputkan? Cukup kirim foto menunya ke chat ini.");
    nyalakanBot(['store_outreach_enabled' => true]);

    $sasaran = tokoBaru('Kopi Senja', '0812-3456-7890', 5);
    tokoBaru('Tanpa Nomor', null, 5);
    tokoBaru('Nomor Ngawur', '12345', 5);
    tokoBaru('Baru Sekali', '081111111111', 1);
    tokoBaru('Sudah Lama', '082222222222', 24 * 10);
    // Outlet baru milik pengguna lama bukan toko baru.
    tokoBaru('Outlet Kedua', '083333333333', 5, ['created_at' => now()->subMonths(3)]);

    $berproduk = tokoBaru('Sudah Isi Produk', '084444444444', 5);
    App\Models\Product::query()->forceCreate(['store_id' => $berproduk->id, 'name' => 'Kopi Susu', 'price' => 15000]);

    $this->artisan('salesbot:follow-up')->assertSuccessful();
    $this->artisan('salesbot:follow-up')->assertSuccessful();

    $kontak = WaContact::sole();

    expect($kontak->phone)->toBe('6281234567890')
        ->and($kontak->user_id)->toBe($sasaran->members->first()->id)
        ->and($kontak->messages()->pluck('kind')->unique()->all())->toBe(['outreach'])
        ->and(kirimanGateway())->toHaveCount(2);

    // Bot tahu nama toko dan tahapnya saat menulis sapaan.
    Http::assertSent(fn ($request) => str_contains($request->url(), 'ai.test')
        && str_contains($request['messages'][0]['content'], 'Toko: "Kopi Senja"')
        && str_contains($request['messages'][0]['content'], 'TAHAP: sudah daftar, produk belum diisi sama sekali.'));
});

it('tidak menyapa toko baru selama saklarnya mati', function () {
    $this->travelTo(now()->setTimezone('Asia/Jakarta')->setTime(10, 0));
    palsukanBot();
    nyalakanBot(['lead_outreach_enabled' => true]);
    tokoBaru('Kopi Senja', '081234567890', 5);

    $this->artisan('salesbot:follow-up')->assertSuccessful();

    expect(kirimanGateway())->toBeEmpty()
        ->and(WaContact::count())->toBe(0);
});

it('mengenali jenis usaha dari chat dan memberi bot fitur khususnya', function () {
    expect(BusinessKnowledge::detect('mau tanya kalau untuk usaha laundry apa bisa'))->toBe(['aplikasi-kasir-laundry'])
        ->and(BusinessKnowledge::detect('saya jualan kopinya di booth'))->toBe(['aplikasi-kasir-cafe'])
        // Dari data lead atau toko, tanpa perlu disebut di chat.
        ->and(BusinessKnowledge::detect('halo kak', ['barbershop']))->toBe(['aplikasi-kasir-barbershop'])
        ->and(BusinessKnowledge::detect('halo kak', ['general']))->toBe([]);

    $laundry = BusinessKnowledge::section('usaha laundry kiloan');

    expect($laundry)
        ->toContain('USAHA LAUNDRY')
        ->toContain('Order per kg atau per pcs')
        ->toContain('Status cucian')
        ->toContain('Order laundry tersedia sejak paket gratis')
        // Hal yang belum ada ikut diberitahukan, supaya bot tidak menjanjikannya.
        ->toContain('Apakah pelanggan mendapat notifikasi WhatsApp otomatis? J: Belum.');

    // Fitur berbayar ditandai; usaha yang tidak dikenal tidak dijabarkan.
    expect(BusinessKnowledge::section('buka coffee shop'))->toContain('Pesan lewat QR meja')->toContain('[hanya paket berbayar]')
        ->and(BusinessKnowledge::section('jual pulsa'))->not->toContain('Fitur yang relevan:')->toContain('jangan mengarang fitur khusus');
});

it('menyertakan info jenis usaha di prompt begitu orangnya menyebut usahanya', function () {
    palsukanBot('Bisa Kak, ada menu Order Laundry.');
    nyalakanBot();

    kirimWebhook(['from' => '6281234567890', 'message' => 'halo'])->assertOk();
    Http::assertSent(fn ($request) => str_contains($request->url(), 'ai.test') && ! str_contains($request['messages'][0]['content'], 'USAHA LAUNDRY'));

    kirimWebhook(['from' => '6281234567890', 'message' => 'bisa buat usaha laundry ga?'])->assertOk();
    Http::assertSent(fn ($request) => str_contains($request->url(), 'ai.test') && str_contains($request['messages'][0]['content'], 'USAHA LAUNDRY'));
});

it('membatasi emoji lewat kode: satu per balasan, dan tidak di dua balasan berturut-turut', function () {
    expect(SalesBotBrain::limitEmoji(['Halo Kak 😊', 'Siap ya 🙏', 'Oke 👍🏻 mantap']))->toBe(['Halo Kak 😊', 'Siap ya', 'Oke mantap'])
        ->and(SalesBotBrain::limitEmoji(['Halo Kak 😊', 'Ada yang bisa dibantu? ☕️'], true))->toBe(['Halo Kak', 'Ada yang bisa dibantu?']);

    palsukanBot(['Halo Kak 😊 ada yang bisa dibantu? 👋', 'Bisa Kak 😊']);
    nyalakanBot();

    kirimWebhook(['from' => '6281234567890', 'message' => 'halo'])->assertOk();
    kirimWebhook(['from' => '6281234567890', 'message' => 'bisa buat toko?'])->assertOk();

    expect(kirimanGateway())->toBe(['Halo Kak 😊 ada yang bisa dibantu?', 'Bisa Kak']);
});

it('tidak memberi bot modul dan fitur paket yang tidak relevan dengan usahanya', function () {
    paketUji();
    $brain = app(SalesBotBrain::class);
    $setting = WaBotSetting::current();

    // Usaha belum diketahui: semua modul tersedia.
    $umum = $brain->systemPrompt($setting);
    expect($umum)->toContain('Resep')->toContain('Antrian Dapur')->toContain('Antrian dapur / kitchen (mode F&B)');

    // Laundry: modul dapur, resep, dan produksi tidak ikut; yang umum tetap ada.
    $laundry = $brain->systemPrompt($setting, null, null, 'usaha laundry kiloan');
    expect($laundry)
        ->toContain('Modul yang hanya bisa dipakai di paket berbayar (yang relevan untuk usaha ini): Piutang Pelanggan')
        ->toContain('Kartu Stempel Digital')
        ->toContain('Shift Kasir')
        ->not->toContain('Resep')
        ->not->toContain('Produksi')
        ->not->toContain('Scan Meja')
        ->not->toContain('Antrian Dapur')
        ->not->toContain('Antrian dapur / kitchen');

    // Cafe tetap melihat semuanya.
    expect($brain->systemPrompt($setting, null, null, 'buka coffee shop'))->toContain('Resep')->toContain('Scan Meja (Menu Digital)');

    expect(BusinessKnowledge::relevantModules(['barbershop']))->not->toContain('Resep')->toContain('Asisten AI')
        ->and(BusinessKnowledge::relevantModules(['bakery']))->toContain('Resep')->toContain('Produksi')->not->toContain('Scan Meja (Menu Digital)');
});

it('mengenali chat yang membahas Kasir UMKM tanpa menangkap obrolan pribadi', function () {
    foreach ([
        'Halo, saya baru mengunjungi situs Kasir UMKM by MaccaPOS dan ingin bertanya tentang paket atau demo singkat.',
        'kak mau tanya aplikasi kasirnya',
        'ini maccapos ya?',
        'harga kasir yang bulanan berapa',
        'saya mau daftar kasir buat toko',
        'ada aplikasi stok barang ga',
    ] as $pesan) {
        expect(TopicFilter::isAboutProduct($pesan))->toBeTrue($pesan);
    }

    foreach ([
        'halo',
        'bro besok jadi futsal?',
        'tadi kasir indomaretnya lama banget',
        'jangan lupa bayar arisan ya',
        'p',
    ] as $pesan) {
        expect(TopicFilter::isAboutProduct($pesan))->toBeFalse($pesan);
    }

    // Kata kunci tambahan dari admin; yang terlalu pendek diabaikan.
    expect(TopicFilter::isAboutProduct('saya lihat promo ramadan di ig', 'promo ramadan, ya'))->toBeTrue()
        ->and(TopicFilter::isAboutProduct('ya besok', 'promo ramadan, ya'))->toBeFalse();
});

it('di nomor pribadi hanya melayani kontak terdaftar dan chat soal Kasir UMKM, sisanya tidak disimpan', function () {
    palsukanBot('Halo Kak, ada yang bisa dibantu?');
    nyalakanBot(['reply_scope' => 'relevant']);
    leadSerius(['whatsapp' => '6281111111111']);

    // Chat pribadi dari nomor tak dikenal: tidak dibalas, tidak disimpan.
    kirimWebhook(['from' => '6285550001111', 'message' => 'bro besok jadi futsal?', 'pushName' => 'Andi'])->assertOk()->assertJson(['ignored' => true]);
    // Balasan pribadi admin dari HP ke nomor itu juga tidak disimpan.
    kirimWebhook(['chat' => '6285550001111@s.whatsapp.net', 'fromMe' => true, 'message' => 'jadi dong'])->assertOk()->assertJson(['ignored' => true]);

    expect(WaContact::count())->toBe(0)
        ->and(WaMessage::count())->toBe(0)
        ->and(kirimanGateway())->toBeEmpty();

    // Lead iklan menyapa: dilayani walau chatnya hanya sapaan.
    kirimWebhook(['from' => '6281111111111', 'message' => 'halo'])->assertOk();
    // Nomor baru yang membahas produk: dilayani, dan chat lanjutannya yang singkat tetap dilayani.
    kirimWebhook(['from' => '6282222222222', 'message' => 'kak mau tanya aplikasi kasirnya'])->assertOk();
    kirimWebhook(['from' => '6282222222222', 'message' => 'berapa?'])->assertOk();

    expect(WaContact::pluck('phone')->sort()->values()->all())->toBe(['6281111111111', '6282222222222'])
        ->and(WaContact::where('phone', '6282222222222')->sole()->messages()->where('direction', 'in')->count())->toBe(2)
        ->and(kirimanGateway())->toHaveCount(3);
});

it('pada mode hanya-terdaftar tidak menyimpan chat nomor lain walau membahas produk', function () {
    palsukanBot();
    nyalakanBot(['reply_scope' => 'known']);

    kirimWebhook(['from' => '6282222222222', 'message' => 'kak mau tanya aplikasi kasirnya'])->assertOk()->assertJson(['ignored' => true]);

    expect(WaContact::count())->toBe(0)->and(kirimanGateway())->toBeEmpty();
});

it('memakai mode nomor pribadi sebagai bawaan', function () {
    expect(WaBotSetting::current()->fresh()->reply_scope)->toBe('relevant');
});
