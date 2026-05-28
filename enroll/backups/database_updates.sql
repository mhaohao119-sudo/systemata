
ALTER TABLE enrollees
  ADD COLUMN IF NOT EXISTS student_id VARCHAR(10) NULL UNIQUE AFTER enrollee_id;

CREATE TABLE IF NOT EXISTS student_id_sequences (
  enrollment_year INT NOT NULL PRIMARY KEY,
  last_sequence INT NOT NULL DEFAULT 0,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

ALTER TABLE users
  ADD COLUMN IF NOT EXISTS employee_name VARCHAR(100) NULL AFTER password_hash,
  ADD COLUMN IF NOT EXISTS status ENUM('Active','Inactive','Archived') NOT NULL DEFAULT 'Active' AFTER role,
  ADD COLUMN IF NOT EXISTS is_archived TINYINT(1) NOT NULL DEFAULT 0 AFTER is_active,
  ADD COLUMN IF NOT EXISTS archived_at DATETIME NULL AFTER is_archived;

UPDATE users
SET employee_name = COALESCE(employee_name, full_name),
    status = CASE WHEN is_active = 1 THEN 'Active' ELSE 'Inactive' END
WHERE employee_name IS NULL OR employee_name = '';

CREATE TABLE IF NOT EXISTS maintenance_records (
  id INT AUTO_INCREMENT PRIMARY KEY,
  module_key VARCHAR(50) NOT NULL,
  code VARCHAR(80) NULL,
  name VARCHAR(150) NOT NULL,
  description TEXT NULL,
  amount DECIMAL(10,2) NULL,
  school_year VARCHAR(20) NULL,
  grade_level VARCHAR(80) NULL,
  status ENUM('Active','Inactive','Archived') NOT NULL DEFAULT 'Active',
  created_by INT NULL,
  updated_by INT NULL,
  archived_at DATETIME NULL,
  created_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
  updated_at TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
  INDEX idx_maintenance_module_status (module_key, status),
  CONSTRAINT fk_maintenance_created_by FOREIGN KEY (created_by) REFERENCES users(user_id) ON DELETE SET NULL,
  CONSTRAINT fk_maintenance_updated_by FOREIGN KEY (updated_by) REFERENCES users(user_id) ON DELETE SET NULL
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- Optional forward-compatible contact split. Existing forms still use contact_number.
ALTER TABLE mother_info
  ADD COLUMN IF NOT EXISTS telephone_number VARCHAR(30) NULL AFTER contact_number,
  ADD COLUMN IF NOT EXISTS mobile_number VARCHAR(30) NULL AFTER telephone_number;

ALTER TABLE father_info
  ADD COLUMN IF NOT EXISTS telephone_number VARCHAR(30) NULL AFTER contact_number,
  ADD COLUMN IF NOT EXISTS mobile_number VARCHAR(30) NULL AFTER telephone_number;

-- Seed suggested maintenance records.
INSERT INTO maintenance_records (module_key, code, name, description)
SELECT 'user_roles', 'ADMIN', 'Admin', 'Full system access'
WHERE NOT EXISTS (SELECT 1 FROM maintenance_records WHERE module_key = 'user_roles' AND code = 'ADMIN');

INSERT INTO maintenance_records (module_key, code, name, description)
SELECT 'user_roles', 'REGISTRAR', 'Registrar', 'Student records, enrollment review, reports'
WHERE NOT EXISTS (SELECT 1 FROM maintenance_records WHERE module_key = 'user_roles' AND code = 'REGISTRAR');

INSERT INTO maintenance_records (module_key, code, name, description)
SELECT 'user_roles', 'CASHIER', 'Cashier', 'Payments, refunds, payment reports'
WHERE NOT EXISTS (SELECT 1 FROM maintenance_records WHERE module_key = 'user_roles' AND code = 'CASHIER');

INSERT INTO maintenance_records (module_key, code, name)
SELECT 'grade_levels', 'NURSERY', 'NURSERY'
WHERE NOT EXISTS (SELECT 1 FROM maintenance_records WHERE module_key = 'grade_levels' AND code = 'NURSERY');

INSERT INTO maintenance_records (module_key, code, name)
SELECT 'grade_levels', 'K1', 'KINDERGARTEN 1'
WHERE NOT EXISTS (SELECT 1 FROM maintenance_records WHERE module_key = 'grade_levels' AND code = 'K1');

INSERT INTO maintenance_records (module_key, code, name)
SELECT 'grade_levels', 'K2', 'KINDERGARTEN 2'
WHERE NOT EXISTS (SELECT 1 FROM maintenance_records WHERE module_key = 'grade_levels' AND code = 'K2');
