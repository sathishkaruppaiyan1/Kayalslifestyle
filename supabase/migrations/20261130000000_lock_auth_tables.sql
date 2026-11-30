-- OTPs and customer profiles must only be reachable by edge functions.
-- The service role bypasses row level security, so the functions keep working;
-- the public (anon) key loses all access.

ALTER TABLE public.otps ADD COLUMN IF NOT EXISTS attempts INTEGER NOT NULL DEFAULT 0;

ALTER TABLE public.otps  ENABLE ROW LEVEL SECURITY;
ALTER TABLE public.users ENABLE ROW LEVEL SECURITY;

DROP POLICY IF EXISTS "Allow all OTP operations" ON public.otps;
DROP POLICY IF EXISTS "Allow all user operations" ON public.users;

REVOKE ALL ON public.otps  FROM anon, authenticated;
REVOKE ALL ON public.users FROM anon, authenticated;
