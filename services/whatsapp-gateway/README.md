# Gateway WhatsApp Kasir UMKM

Layanan Node kecil (Baileys, tanpa browser) yang menautkan satu nomor WhatsApp
pusat ke aplikasi. Nomor ditautkan dengan memindai QR di
**Super Admin > Bot WhatsApp**; setelah itu gateway mengirim pesan dari
aplikasi dan meneruskan chat masuk ke bot.

## Menjalankan

```bash
cd services/whatsapp-gateway
cp .env.example .env      # isi GATEWAY_API_KEY (minimal 16 karakter)
npm install --omit=dev
node index.js             # atau: pm2 start ecosystem.config.cjs && pm2 save
```

Di `.env` aplikasi Laravel:

```
WHATSAPP_GATEWAY_URL=http://127.0.0.1:3000
WHATSAPP_TOKEN=<sama dengan GATEWAY_API_KEY>
```

Lalu buka Super Admin > Bot WhatsApp, tekan **Sambungkan**, dan pindai QR dari
WhatsApp di HP (Perangkat tertaut > Tautkan perangkat).

## Catatan

- Kredensial tautan tersimpan di `data/auth`. Jangan dihapus dan jangan di-commit.
  Selama folder itu ada, gateway menyambung sendiri setelah restart.
- Jalankan hanya satu proses per nomor. Dua proses dengan kredensial yang sama
  saling memutus.
- Gateway hanya mendengarkan di `127.0.0.1`. Bila harus diakses dari server
  lain, pasang di belakang HTTPS dan ganti `HOST`.
- Chat grup, status, dan saluran tidak diteruskan. Tanda dibaca tidak dikirim.
