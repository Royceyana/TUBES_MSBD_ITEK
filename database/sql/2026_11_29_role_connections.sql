-- =====================================================================================
-- Kafe Kaleng | Dukungan koneksi database per peran
-- Aplikasi menghubungkan tiap peran ke PostgreSQL memakai akun login sendiri
-- (owner_kafe, admin_kafe, staff_kasir, staff_chef, staff_waitress), bukan lewat SET ROLE.
--
-- Prasyarat: 2026_11_17_roles.sql dan 2026_11_17_set_role_support.sql sudah dijalankan, dan kata
-- sandi kelima akun sudah diatur (salin 2026_11_17_roles_passwords.sql.example ke luar repo).
-- Jalankan manual sebagai postgres:
--   psql -U postgres -d kafe_kaleng -f database/sql/2026_11_29_role_connections.sql
-- Aman dijalankan ulang.
-- =====================================================================================

-- Hak tabel dan prosedur tiap peran ada di role kafe_web_<peran>. Akun login hanya menjadi anggota
-- kafe_role_<peran> (hak lebih sempit), jadi perlu menjadi anggota kafe_web_<peran> juga.
GRANT kafe_web_owner    TO owner_kafe;
GRANT kafe_web_admin    TO admin_kafe;
GRANT kafe_web_kasir    TO staff_kasir;
GRANT kafe_web_dapur    TO staff_chef;
GRANT kafe_web_waitress TO staff_waitress;

-- Pemeriksaan: tiap akun harus anggota role web dan role group perannya.
--   SELECT r.rolname AS akun, g.rolname AS anggota_dari
--     FROM pg_auth_members m
--     JOIN pg_roles r ON r.oid = m.member JOIN pg_roles g ON g.oid = m.roleid
--    WHERE r.rolname IN ('owner_kafe','admin_kafe','staff_kasir','staff_chef','staff_waitress')
--    ORDER BY 1, 2;
