#!/usr/bin/env bash
# deploy.sh: Skrip Deployment Otomatis Smart Komposter
# Platform: Ubuntu / Debian Linux VPS

set -e

echo "🚀 [1/5] Memulai deployment Smart Komposter Web..."

# Pastikan Docker dan Docker Compose terinstall
if ! command -v docker &> /dev/null; then
    echo "❌ Docker belum terinstall. Silakan install Docker terlebih dahulu."
    exit 1
fi

# Cek keberadaan file konfigurasi lingkungan (.env)
if [ ! -f .env ]; then
    echo "⚠️  File .env tidak ditemukan. Menyalin dari .env.example..."
    cp .env.example .env
    echo "🛑 PERINGATAN KEAMANAN: File .env baru dibuat dari template .env.example."
    echo "❗ Demi keamanan sistem, silakan edit file .env dan ubah kata sandi database & SMART_COMPOSTER_DEVICE_TOKEN sebelum melanjutkan."
    echo "Jalankan kembali ./deploy/deploy.sh setelah file .env telah dikonfigurasi."
    exit 1
fi

echo "📦 [2/5] Menyiapkan network dan volume data..."
docker network create smartkomposter_network 2>/dev/null || true

echo "🔨 [3/5] Membangun image dan menyalakan container (Multi-Container Stack)..."
docker compose down --remove-orphans 2>/dev/null || true
docker compose up -d --build

echo "⏳ [4/5] Menunggu inisialisasi basis data..."
sleep 5

echo "🔍 [5/5] Memeriksa status kesehatan container..."
docker compose ps

echo "============================================================"
echo "✅ DEPLOYMENT BERHASIL!"
echo "Aplikasi berjalan pada port yang telah dikonfigurasi (default: 8080)."
echo "Periksa log dengan perintah: docker compose logs -f"
echo "============================================================"
