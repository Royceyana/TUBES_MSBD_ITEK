-- =====================================================================================
-- Kafe Kaleng | Persempit hak kafe_web_kasir pada tabel users
-- Kasir hanya butuh id dan nama (nama kasir di struk), bukan seluruh kolom (termasuk hash kata sandi).
-- Prasyarat: PosController::receipt memakai load('user:id,name') (sudah di patch ini).
-- Jalankan manual sebagai postgres:
--   psql -U postgres -d kafe_kaleng -f database/sql/2026_12_01_users_column_grant.sql
-- Aman dijalankan ulang. Catatan: 2026_11_17_roles.sql memberi SELECT penuh lagi saat dijalankan ulang,
-- jadi jalankan file ini sesudahnya (atau ubah baris GRANT users di roles.sql seperti di bawah).
-- =====================================================================================
REVOKE SELECT ON users FROM kafe_web_kasir;
GRANT  SELECT (id, name) ON users TO kafe_web_kasir;
-- (hak SELECT (id) + UPDATE (remember_token, updated_at) untuk logout tetap berlaku)

-- Pemeriksaan (harus: id, name saja):
--   SELECT column_name FROM information_schema.column_privileges
--    WHERE grantee = 'kafe_web_kasir' AND table_name = 'users' AND privilege_type = 'SELECT';
