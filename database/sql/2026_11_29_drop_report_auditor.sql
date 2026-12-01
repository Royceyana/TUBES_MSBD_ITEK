-- =====================================================================================
-- Kafe Kaleng | Menghapus akun kafe_report dan kafe_auditor dari database yang sudah ada
-- Kedua akun tidak dipakai aplikasi Laravel. Skrip 2026_11_17_roles.sql tidak lagi membuatnya.
-- Jalankan manual sebagai postgres:
--   psql -U postgres -d kafe_kaleng -f database/sql/2026_11_29_drop_report_auditor.sql
-- Aman dijalankan ulang (tidak error bila akunnya sudah tidak ada).
-- =====================================================================================
DO $$
DECLARE r text;
BEGIN
    FOREACH r IN ARRAY ARRAY['kafe_report', 'kafe_auditor'] LOOP
        IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = r) THEN
            EXECUTE format('DROP OWNED BY %I', r);   -- mencabut semua hak yang pernah diberikan
            EXECUTE format('DROP ROLE %I', r);
        END IF;
    END LOOP;
END $$;
