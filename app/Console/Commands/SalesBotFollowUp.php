<?php

namespace App\Console\Commands;

use App\Models\AdLead;
use App\Models\Store;
use App\Models\User;
use App\Models\WaBotSetting;
use App\Models\WaContact;
use App\Models\WaMessage;
use App\Services\SalesBot\SalesBotService;
use App\Support\AdLeadQualifier;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

/**
 * Tindak lanjut otomatis bot CS/Sales, dijalankan penjadwal tiap 15 menit:
 *  1. menyapa lead iklan yang baru mengisi form dan belum di-chat;
 *  2. menyapa toko yang baru daftar, punya nomor WhatsApp, dan produknya masih kosong;
 *  3. menindaklanjuti percakapan yang menggantung (pesan terakhir dari kita, belum dibalas).
 *
 * Hanya mengirim pada jam aktif, dibatasi per jalan dan per hari, dan tidak
 * pernah menyentuh kontak yang minta berhenti, dijeda, atau sedang ditangani admin.
 */
class SalesBotFollowUp extends Command
{
    protected $signature = 'salesbot:follow-up {--dry-run : Tampilkan siapa yang akan dihubungi tanpa mengirim}';

    protected $description = 'Sapa lead iklan dan toko baru, lalu tindak lanjuti chat WhatsApp yang belum dibalas';

    public function handle(SalesBotService $bot): int
    {
        $setting = WaBotSetting::current();
        $dryRun = (bool) $this->option('dry-run');

        if (! $setting->enabled || (! $setting->lead_outreach_enabled && ! $setting->store_outreach_enabled && ! $setting->followup_enabled)) {
            $this->info('Follow-up bot tidak aktif.');

            return self::SUCCESS;
        }

        if (! $dryRun && ! $setting->withinActiveHours()) {
            $this->info('Di luar jam aktif.');

            return self::SUCCESS;
        }

        $sentToday = WaMessage::query()
            ->whereIn('kind', ['followup', 'outreach'])
            ->where('status', 'sent')
            ->where('created_at', '>=', now()->setTimezone(config('salesbot.timezone', 'Asia/Jakarta'))->startOfDay()->utc())
            ->distinct()
            ->count('wa_contact_id');

        $budget = min((int) config('salesbot.max_per_run', 5), max(0, $setting->daily_followup_limit - $sentToday));

        if ($budget <= 0) {
            $this->info('Batas harian tercapai.');

            return self::SUCCESS;
        }

        $sent = 0;

        if ($setting->lead_outreach_enabled) {
            foreach ($this->leadsToGreet($budget) as $lead) {
                if ($dryRun) {
                    $this->line("Sapa lead: {$lead->name} ({$lead->business_name}) +{$lead->whatsapp}");

                    continue;
                }

                $result = $bot->sendOutreach($lead, $setting);
                $this->line("Lead #{$lead->id}: {$result}");
                $sent += $this->afterSend($result);

                if ($sent >= $budget) {
                    break;
                }
            }
        }

        if ($setting->store_outreach_enabled && $sent < $budget) {
            foreach ($this->storesToGreet($budget - $sent) as $row) {
                if ($dryRun) {
                    $this->line("Sapa toko baru: {$row['store']->name} ({$row['owner']->name}) +{$row['phone']}");

                    continue;
                }

                $result = $bot->sendStoreOutreach($row['store'], $row['owner'], $row['phone'], $setting);
                $this->line("Toko #{$row['store']->id}: {$result}");
                $sent += $this->afterSend($result);

                if ($sent >= $budget) {
                    break;
                }
            }
        }

        if ($setting->followup_enabled && $sent < $budget) {
            foreach ($this->contactsToFollowUp($setting, $budget - $sent) as $contact) {
                if ($dryRun) {
                    $this->line('Follow-up ke-'.($contact->followup_count + 1).": {$contact->displayName()} +{$contact->phone}");

                    continue;
                }

                $result = $bot->sendFollowUp($contact, $setting);
                $this->line("Kontak #{$contact->id}: {$result}");
                $sent += $this->afterSend($result);

                if ($sent >= $budget) {
                    break;
                }
            }
        }

        $this->info($dryRun ? 'Selesai (uji, tidak ada yang dikirim).' : "Terkirim: {$sent}.");

        return self::SUCCESS;
    }

    /**
     * Lead serius yang belum dihubungi dan belum pernah di-chat.
     *
     * @return Collection<int, AdLead>
     */
    private function leadsToGreet(int $limit): Collection
    {
        return AdLead::query()
            ->qualified()
            ->where('status', 'new')
            ->where('created_at', '<=', now()->subMinutes((int) config('salesbot.outreach_min_minutes', 3)))
            ->where('created_at', '>=', now()->subDays((int) config('salesbot.outreach_max_days', 14)))
            ->whereNotIn('whatsapp', WaContact::query()
                ->where(fn ($q) => $q->whereNotNull('last_message_at')->orWhereNotNull('opted_out_at'))
                ->select('phone'))
            ->orderByRaw("CASE tier WHEN 'hot' THEN 0 ELSE 1 END")
            ->orderBy('created_at')
            ->limit($limit)
            ->get();
    }

    /**
     * Toko yang baru didaftarkan pemilik baru, punya nomor WhatsApp yang valid,
     * produknya masih kosong, dan pemiliknya belum pernah di-chat.
     *
     * @return Collection<int, array{store: Store, owner: User, phone: string}>
     */
    private function storesToGreet(int $limit): Collection
    {
        $oldest = now()->subDays((int) config('salesbot.store_outreach_max_days', 3));
        $newest = now()->subHours((int) config('salesbot.store_outreach_min_hours', 3));

        return Store::query()
            ->where('is_active', true)
            ->whereBetween('created_at', [$oldest, $newest])
            ->whereDoesntHave('products')
            // Pemilik = anggota owner/admin pertama, sama seperti di dashboard Super Admin.
            ->with(['members' => fn ($q) => $q->wherePivotIn('role', ['owner', 'admin'])->orderBy('store_user.created_at')->orderBy('users.id')])
            ->orderBy('created_at')
            ->limit(100)
            ->get()
            ->map(function (Store $store) use ($oldest): ?array {
                $owner = $store->members->first()
                    ?? $store->users()->whereIn('role', ['owner', 'admin'])->orderBy('id')->first();

                // Outlet tambahan milik pengguna lama bukan "toko baru", begitu juga toko buatan super admin.
                if (! $owner || $owner->is_super_admin || $owner->created_at?->lt($oldest)) {
                    return null;
                }

                $phone = AdLeadQualifier::normalizeWhatsapp($owner->phone);

                return $phone === null ? null : ['store' => $store, 'owner' => $owner, 'phone' => $phone];
            })
            ->filter()
            ->unique('phone')
            ->reject(fn (array $row) => WaContact::query()
                ->where('phone', $row['phone'])
                ->where(fn ($q) => $q->whereNotNull('last_message_at')->orWhereNotNull('opted_out_at'))
                ->exists())
            ->take($limit)
            ->values();
    }

    /**
     * Kontak yang pesan terakhirnya dari kita dan sudah melewati jeda follow-up berikutnya.
     *
     * @return Collection<int, WaContact>
     */
    private function contactsToFollowUp(WaBotSetting $setting, int $limit): Collection
    {
        $schedule = $setting->followupSchedule();

        return WaContact::query()
            ->with('lead')
            ->whereNull('opted_out_at')
            ->where('bot_paused', false)
            ->where('needs_human', false)
            ->where(fn ($q) => $q->whereNull('paused_until')->orWhere('paused_until', '<=', now()))
            ->whereNotNull('last_outbound_at')
            ->where(fn ($q) => $q->whereNull('last_inbound_at')->orWhereColumn('last_outbound_at', '>', 'last_inbound_at'))
            ->where('followup_count', '<', count($schedule))
            // Jeda terpendek dulu sebagai saringan kasar; jeda tepatnya dicek per kontak di bawah.
            ->where('last_outbound_at', '<=', now()->subHours(min($schedule)))
            ->orderBy('last_outbound_at')
            ->limit($limit * 5)
            ->get()
            ->filter(function (WaContact $contact) use ($schedule): bool {
                // Lead yang sudah jadi pengguna atau ditandai tidak lanjut: jangan dikejar.
                if (in_array($contact->lead?->status, ['converted', 'dropped'], true)) {
                    return false;
                }

                $wait = $schedule[$contact->followup_count] ?? null;

                return $wait !== null && $contact->last_outbound_at->lte(now()->subHours($wait));
            })
            ->take($limit)
            ->values();
    }

    /** Beri jarak antar kiriman supaya tidak terlihat seperti siaran massal. */
    private function afterSend(string $result): int
    {
        if ($result !== 'sent') {
            return 0;
        }

        if (! app()->runningUnitTests()) {
            sleep(random_int(5, 15));
        }

        return 1;
    }
}
