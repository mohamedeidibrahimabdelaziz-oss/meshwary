-- Meshwary PostgreSQL foundation. Apply only to a new staging database after review.
-- Existing MySQL production data is intentionally untouched.
BEGIN;
CREATE TABLE IF NOT EXISTS provinces (id uuid PRIMARY KEY DEFAULT gen_random_uuid(), code text NOT NULL UNIQUE, name_ar text NOT NULL, name_en text, created_at timestamptz NOT NULL DEFAULT now());
CREATE TABLE IF NOT EXISTS districts (id uuid PRIMARY KEY DEFAULT gen_random_uuid(), province_id uuid NOT NULL REFERENCES provinces(id), name_ar text NOT NULL, name_en text, UNIQUE (province_id,name_ar));
CREATE TABLE IF NOT EXISTS youth_centers (id uuid PRIMARY KEY DEFAULT gen_random_uuid(), district_id uuid NOT NULL REFERENCES districts(id), name_ar text NOT NULL, name_en text, address text, is_active boolean NOT NULL DEFAULT true, UNIQUE (district_id,name_ar));
CREATE TABLE IF NOT EXISTS persons (
 id uuid PRIMARY KEY DEFAULT gen_random_uuid(), full_name_ar text NOT NULL, full_name_en text,
 national_id_ciphertext bytea, national_id_nonce bytea, national_id_tag bytea, national_id_lookup_hmac bytea UNIQUE,
 date_of_birth date, gender text CHECK (gender IN ('male','female','unspecified')), phone text, email text,
 current_province_id uuid REFERENCES provinces(id), address text, pii_key_version smallint,
 created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now(),
 CHECK ((national_id_ciphertext IS NULL AND national_id_nonce IS NULL AND national_id_tag IS NULL AND national_id_lookup_hmac IS NULL)
 OR (national_id_ciphertext IS NOT NULL AND national_id_nonce IS NOT NULL AND national_id_tag IS NOT NULL AND national_id_lookup_hmac IS NOT NULL))
);
CREATE TABLE IF NOT EXISTS accounts (
 id uuid PRIMARY KEY DEFAULT gen_random_uuid(), person_id uuid NOT NULL REFERENCES persons(id), email text UNIQUE, phone text,
 password_hash text NOT NULL, status text NOT NULL DEFAULT 'invited' CHECK (status IN ('invited','active','locked','disabled')),
 email_verified_at timestamptz, last_login_at timestamptz, failed_login_count integer NOT NULL DEFAULT 0 CHECK (failed_login_count >= 0),
 locked_until timestamptz, created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now()
);
CREATE TABLE IF NOT EXISTS roles (id uuid PRIMARY KEY DEFAULT gen_random_uuid(), code text NOT NULL UNIQUE, name_ar text NOT NULL);
INSERT INTO roles(code,name_ar) VALUES ('national_admin','مدير المنصة على المستوى المركزي'),('governorate_admin','مدير المحافظة'),('center_admin','مدير مركز الشباب'),('trainer','مدرب'),('ambassador','سفير مشواري'),('volunteer','متطوع مساعد سفير'),('participant','مستفيد') ON CONFLICT(code) DO NOTHING;
CREATE TABLE IF NOT EXISTS account_roles (
 id uuid PRIMARY KEY DEFAULT gen_random_uuid(), account_id uuid NOT NULL REFERENCES accounts(id), role_id uuid NOT NULL REFERENCES roles(id),
 scope_type text NOT NULL DEFAULT 'national' CHECK (scope_type IN ('national','province','district','center')), scope_id uuid,
 granted_by uuid REFERENCES accounts(id), granted_at timestamptz NOT NULL DEFAULT now(), revoked_at timestamptz
);
CREATE UNIQUE INDEX IF NOT EXISTS account_roles_active_scope_uq ON account_roles(account_id,role_id,scope_type,COALESCE(scope_id,'00000000-0000-0000-0000-000000000000'::uuid)) WHERE revoked_at IS NULL;
CREATE TABLE IF NOT EXISTS programs (id uuid PRIMARY KEY DEFAULT gen_random_uuid(), code text NOT NULL UNIQUE, name_ar text NOT NULL, description text, is_active boolean NOT NULL DEFAULT true, created_at timestamptz NOT NULL DEFAULT now());
CREATE TABLE IF NOT EXISTS program_cycles (
 id uuid PRIMARY KEY DEFAULT gen_random_uuid(), program_id uuid NOT NULL REFERENCES programs(id), title text NOT NULL,
 province_id uuid REFERENCES provinces(id), center_id uuid REFERENCES youth_centers(id), starts_on date, ends_on date,
 capacity integer CHECK (capacity IS NULL OR capacity >= 0), status text NOT NULL DEFAULT 'draft' CHECK (status IN ('draft','open','in_progress','completed','cancelled')),
 created_by uuid REFERENCES accounts(id), created_at timestamptz NOT NULL DEFAULT now(), CHECK (ends_on IS NULL OR starts_on IS NULL OR ends_on >= starts_on)
);
CREATE TABLE IF NOT EXISTS training_sessions (id uuid PRIMARY KEY DEFAULT gen_random_uuid(), cycle_id uuid NOT NULL REFERENCES program_cycles(id), title text NOT NULL, starts_at timestamptz NOT NULL, ends_at timestamptz, location text, trainer_account_id uuid REFERENCES accounts(id), created_at timestamptz NOT NULL DEFAULT now(), CHECK (ends_at IS NULL OR ends_at > starts_at));
CREATE TABLE IF NOT EXISTS enrollments (id uuid PRIMARY KEY DEFAULT gen_random_uuid(), cycle_id uuid NOT NULL REFERENCES program_cycles(id), person_id uuid NOT NULL REFERENCES persons(id), status text NOT NULL DEFAULT 'pending' CHECK (status IN ('pending','accepted','waitlisted','rejected','withdrawn','completed')), applied_at timestamptz NOT NULL DEFAULT now(), decided_by uuid REFERENCES accounts(id), decided_at timestamptz, UNIQUE(cycle_id,person_id));
CREATE INDEX IF NOT EXISTS enrollments_cycle_status_idx ON enrollments(cycle_id,status);
CREATE TABLE IF NOT EXISTS attendance (id uuid PRIMARY KEY DEFAULT gen_random_uuid(), session_id uuid NOT NULL REFERENCES training_sessions(id), enrollment_id uuid NOT NULL REFERENCES enrollments(id), status text NOT NULL CHECK (status IN ('present','absent','late','excused')), recorded_by uuid NOT NULL REFERENCES accounts(id), recorded_at timestamptz NOT NULL DEFAULT now(), note text, UNIQUE(session_id,enrollment_id));
CREATE TABLE IF NOT EXISTS signature_templates (id uuid PRIMARY KEY DEFAULT gen_random_uuid(), name text NOT NULL, scope_type text NOT NULL CHECK (scope_type IN ('national','province','district','center')), scope_id uuid, is_active boolean NOT NULL DEFAULT true, created_by uuid REFERENCES accounts(id), created_at timestamptz NOT NULL DEFAULT now());
CREATE TABLE IF NOT EXISTS signature_template_versions (id uuid PRIMARY KEY DEFAULT gen_random_uuid(), template_id uuid NOT NULL REFERENCES signature_templates(id), version integer NOT NULL CHECK (version > 0), layout_json jsonb NOT NULL, signer_snapshot jsonb NOT NULL DEFAULT '[]'::jsonb, created_at timestamptz NOT NULL DEFAULT now(), UNIQUE(template_id,version));
CREATE TABLE IF NOT EXISTS document_jobs (id uuid PRIMARY KEY DEFAULT gen_random_uuid(), idempotency_key text NOT NULL UNIQUE, job_type text NOT NULL CHECK (job_type IN ('certificate','report','export')), payload jsonb NOT NULL, status text NOT NULL DEFAULT 'queued' CHECK (status IN ('queued','processing','completed','failed')), attempts integer NOT NULL DEFAULT 0 CHECK (attempts >= 0), error_code text, created_by uuid REFERENCES accounts(id), created_at timestamptz NOT NULL DEFAULT now(), updated_at timestamptz NOT NULL DEFAULT now());
CREATE TABLE IF NOT EXISTS documents (id uuid PRIMARY KEY DEFAULT gen_random_uuid(), person_id uuid REFERENCES persons(id), enrollment_id uuid REFERENCES enrollments(id), template_version_id uuid REFERENCES signature_template_versions(id), storage_key text NOT NULL UNIQUE, sha256 text NOT NULL, document_type text NOT NULL, issued_at timestamptz NOT NULL DEFAULT now(), metadata_snapshot jsonb NOT NULL DEFAULT '{}'::jsonb);
CREATE TABLE IF NOT EXISTS password_reset_tokens (id uuid PRIMARY KEY DEFAULT gen_random_uuid(), account_id uuid NOT NULL REFERENCES accounts(id), token_hash bytea NOT NULL UNIQUE, expires_at timestamptz NOT NULL, consumed_at timestamptz, created_at timestamptz NOT NULL DEFAULT now());
CREATE INDEX IF NOT EXISTS password_reset_active_idx ON password_reset_tokens(account_id,expires_at) WHERE consumed_at IS NULL;
CREATE TABLE IF NOT EXISTS audit_logs (id bigserial PRIMARY KEY, actor_account_id uuid REFERENCES accounts(id), action text NOT NULL, entity_type text NOT NULL, entity_id uuid, scope_type text, scope_id uuid, request_id text, metadata jsonb NOT NULL DEFAULT '{}'::jsonb, created_at timestamptz NOT NULL DEFAULT now());
CREATE INDEX IF NOT EXISTS audit_logs_entity_idx ON audit_logs(entity_type,entity_id,created_at DESC);
CREATE TABLE IF NOT EXISTS outbox_events (id uuid PRIMARY KEY DEFAULT gen_random_uuid(), aggregate_type text NOT NULL, aggregate_id uuid NOT NULL, event_type text NOT NULL, payload jsonb NOT NULL, published_at timestamptz, created_at timestamptz NOT NULL DEFAULT now());
CREATE INDEX IF NOT EXISTS outbox_unpublished_idx ON outbox_events(created_at) WHERE published_at IS NULL;
COMMIT;
