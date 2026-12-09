// pm2 start ecosystem.config.cjs  (pengaturan dibaca dari .env di folder ini)
module.exports = {
    apps: [
        {
            name: 'kasir-whatsapp-gateway',
            script: 'index.js',
            cwd: __dirname,
            instances: 1, // satu nomor = satu proses; jangan dijalankan ganda
            exec_mode: 'fork',
            autorestart: true,
            watch: false,
            max_memory_restart: '400M',
            restart_delay: 4000,
            error_file: './logs/err.log',
            out_file: './logs/out.log',
            merge_logs: true,
            time: true,
        },
    ],
};
