-- Role permissions and atomic enrollment admission.
BEGIN;
CREATE TABLE IF NOT EXISTS permissions (
 id uuid PRIMARY KEY DEFAULT gen_random_uuid(),
 code text NOT NULL UNIQUE,
 description_ar text NOT NULL
);
CREATE TABLE IF NOT EXISTS role_permissions (
 role_id uuid NOT NULL REFERENCES roles(id),
 permission_id uuid NOT NULL REFERENCES permissions(id),
 PRIMARY KEY(role_id,permission_id)
);
INSERT INTO permissions(code,description_ar) VALUES
 ('people.read','عرض ملفات الأشخاص'),('people.write','إدارة ملفات الأشخاص'),
 ('accounts.manage','إدارة الحسابات والأدوار'),('programs.manage','إدارة البرامج والدورات'),
 ('enrollments.manage','إدارة التسجيلات'),('attendance.manage','تسجيل الحضور'),
 ('documents.issue','إصدار الشهادات والتقارير'),('reports.read','عرض التقارير'),
 ('settings.manage','إدارة إعدادات المنصة'),('audit.read','عرض سجل العمليات')
ON CONFLICT(code) DO NOTHING;
-- Default role grants are deliberately conservative; scope checks remain mandatory in the API.
INSERT INTO role_permissions(role_id,permission_id)
SELECT r.id,p.id FROM roles r CROSS JOIN permissions p
WHERE r.code='national_admin'
ON CONFLICT DO NOTHING;
INSERT INTO role_permissions(role_id,permission_id)
SELECT r.id,p.id FROM roles r JOIN permissions p ON p.code IN ('people.read','programs.manage','enrollments.manage','attendance.manage','documents.issue','reports.read')
WHERE r.code='governorate_admin'
ON CONFLICT DO NOTHING;
INSERT INTO role_permissions(role_id,permission_id)
SELECT r.id,p.id FROM roles r JOIN permissions p ON p.code IN ('people.read','enrollments.manage','attendance.manage','documents.issue','reports.read')
WHERE r.code='center_admin'
ON CONFLICT DO NOTHING;
INSERT INTO role_permissions(role_id,permission_id)
SELECT r.id,p.id FROM roles r JOIN permissions p ON p.code IN ('people.read','attendance.manage')
WHERE r.code='trainer'
ON CONFLICT DO NOTHING;
INSERT INTO role_permissions(role_id,permission_id)
SELECT r.id,p.id FROM roles r JOIN permissions p ON p.code IN ('people.read','enrollments.manage','attendance.manage')
WHERE r.code='ambassador'
ON CONFLICT DO NOTHING;
INSERT INTO role_permissions(role_id,permission_id)
SELECT r.id,p.id FROM roles r JOIN permissions p ON p.code IN ('people.read','attendance.manage')
WHERE r.code='volunteer'
ON CONFLICT DO NOTHING;

CREATE OR REPLACE FUNCTION admit_enrollment(p_cycle_id uuid,p_person_id uuid,p_actor uuid)
RETURNS TABLE(enrollment_id uuid,enrollment_status text)
LANGUAGE plpgsql AS $$
DECLARE v_capacity integer; v_cycle_status text; v_used integer; v_status text;
BEGIN
  SELECT capacity,status INTO v_capacity,v_cycle_status
  FROM program_cycles WHERE id=p_cycle_id FOR UPDATE;
  IF NOT FOUND THEN RAISE EXCEPTION 'cycle_not_found'; END IF;
  IF v_cycle_status <> 'open' THEN RAISE EXCEPTION 'enrollment_closed'; END IF;
  IF EXISTS (SELECT 1 FROM enrollments e WHERE e.cycle_id=p_cycle_id AND e.person_id=p_person_id) THEN
    RAISE EXCEPTION 'already_enrolled';
  END IF;
  SELECT count(*) INTO v_used FROM enrollments
  WHERE cycle_id=p_cycle_id AND status IN ('pending','accepted');
  IF v_capacity IS NOT NULL AND v_used >= v_capacity THEN
    v_status := 'waitlisted';
  ELSE
    v_status := 'accepted';
  END IF;
  INSERT INTO enrollments(cycle_id,person_id,status,decided_by,decided_at)
  VALUES(p_cycle_id,p_person_id,v_status,p_actor,now())
  RETURNING id,status INTO enrollment_id,enrollment_status;
  RETURN NEXT;
END;
$$;
COMMIT;
