# QUICK REFERENCE: ISSUES & FIXES

## 🚨 CRITICAL ISSUES (FIX IMMEDIATELY)

### 1. NO PRIMARY KEYS ON 18+ TABLES
**Status**: ❌ NOT FIXED  
**Severity**: CRITICAL  
**Risk**: Data duplication, corruption, orphaned records  
**Files**:
- roriri_points_project.sql (line 30+)
- All table definitions

**Fix**:
```bash
# Run: DATABASE_MIGRATION_CRITICAL.sql (Phase 1)
# Approx time: 1-2 hours
# Test: Verify all tables have PRIMARY KEY
```

---

### 2. ZERO FOREIGN KEY CONSTRAINTS
**Status**: ❌ NOT FIXED  
**Severity**: CRITICAL  
**Risk**: Data integrity failures, orphaned records, inconsistency  
**Files**:
- roriri_points_project.sql (end of file)

**Fix**:
```bash
# Run: DATABASE_MIGRATION_CRITICAL.sql (Phase 3)
# Approx time: 1-2 hours
# Test: Verify no orphaned records after cascade rules
```

**Sample FK Constraint**:
```sql
ALTER TABLE assignments
    ADD CONSTRAINT fk_assignments_employee_id 
        FOREIGN KEY (employee_id) REFERENCES person(id) 
        ON DELETE CASCADE ON UPDATE CASCADE;
```

---

### 3. PLAIN TEXT PASSWORDS STORED 🔴 SECURITY BREACH
**Status**: ❌ NOT FIXED  
**Severity**: CRITICAL  
**Risk**: If database breached, all passwords exposed  
**Files**:
- employee_people.plain_password
- employee_profile.plain_password
- add_employee.php (line ~72)
- login_handler.php (all functions)

**Affected Employees**: 9 employees with plain text passwords

**Fix**:
1. Create `password_utils.php` (SECURITY_AND_CODE_FIXES.md)
2. Update `add_employee.php` to use `hashPassword()` and `generateSecurePassword()`
3. Update `login_handler.php` to use `verifyPassword()`
4. Remove plain_password column after migration
5. Hash all existing passwords using bcrypt

**SQL to hash existing passwords**:
```sql
-- BACKUP FIRST!
-- Generate hashes using PHP script, then update
UPDATE employee_profile SET plain_password = NULL;
ALTER TABLE employee_profile DROP COLUMN plain_password;
ALTER TABLE employee_people DROP COLUMN plain_password;
```

**Approx time**: 2-3 hours

---

### 4. MISSING admin_people TABLE
**Status**: ❌ NOT FIXED  
**Severity**: CRITICAL  
**Risk**: Login fails, code references missing table  
**Files**:
- login_handler.php (line ~40)
- roriri_points_project.sql (missing definition)

**Fix**:
```bash
# Run: DATABASE_MIGRATION_CRITICAL.sql (Phase 2)
```

**Create statement**:
```sql
CREATE TABLE admin_people (
    id INT UNSIGNED NOT NULL PRIMARY KEY,
    username VARCHAR(50) NOT NULL UNIQUE,
    password_hash VARCHAR(255) NOT NULL,
    created_at DATETIME DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME,
    status VARCHAR(30) DEFAULT 'active',
    FOREIGN KEY (id) REFERENCES person(id) ON DELETE CASCADE
);
```

**Approx time**: 30 minutes

---

### 5. FILE UPLOAD VULNERABILITIES
**Status**: ❌ NOT FIXED  
**Severity**: CRITICAL  
**Risk**: Arbitrary file upload, remote code execution  
**Files**:
- profile_photo.php (no magic byte validation)
- chat_api.php (file upload handling)
- Uploads stored in web-accessible directory

**Issues**:
- ❌ No magic byte validation (files can be spoofed)
- ❌ MIME type from client (easily faked)
- ❌ Files stored in `/uploads/` (within web root)
- ❌ PHP execution possible in upload dir

**Fix**:
1. Create `file_upload_utils.php` (SECURITY_AND_CODE_FIXES.md)
2. Replace all upload code with `saveUploadedFile()` function
3. Create `/secure_uploads/` outside web root
4. Configure .htaccess to prevent PHP execution in upload dir
5. Validate magic bytes before accepting files

**.htaccess for upload directory**:
```
<FilesMatch "\.php$">
    deny from all
</FilesMatch>
<FilesMatch "\.phtml$">
    deny from all
</FilesMatch>
```

**Approx time**: 2-3 hours

---

## ⚠️ HIGH PRIORITY ISSUES (FIX WITHIN 1 WEEK)

### 6. DUPLICATE DATA STRUCTURES (Violates 2NF/3NF)
**Status**: ❌ NOT FIXED  
**Severity**: HIGH  
**Risk**: Data inconsistency, update anomalies  
**Files**:
- person table
- employee_profile table
- employee_people table (SHOULD BE DELETED)

**Problem**: Same data in 3 tables:
- name, email, phone, address stored in person AND employee_people
- profile_photo stored in person AND employee_people
- passwords stored in person AND employee_people

**Fix**: Delete `employee_people` table entirely
```sql
-- After migrating data to proper tables
DROP TABLE employee_people;
```

**Approx time**: 1-2 hours

---

### 7. NO INDEXES (Performance Issues)
**Status**: ❌ NOT FIXED  
**Severity**: HIGH  
**Risk**: Slow queries, database lock-ups at scale  
**Files**:
- All tables missing strategic indexes

**Fix**:
```bash
# Run: DATABASE_MIGRATION_CRITICAL.sql (Phase 4)
# Creates 26+ indexes on foreign keys, search columns, filter columns
```

**Approx time**: 1-2 hours

---

### 8. SQL INJECTION RISKS (MEDIUM)
**Status**: ⚠️ PARTIALLY VULNERABLE  
**Severity**: HIGH  
**Risk**: Database compromise  
**Files**:
- Most files use prepared statements (GOOD)
- Some edge cases not validated

**Review checklist**:
- ✅ login_handler.php uses parameterized queries
- ✅ chat_api.php uses parameterized queries  
- ✅ admin_dashboard.php - TODO: verify all queries
- ✅ add_employee.php - uses prepared statements

**Always verify**:
```php
// GOOD - Prepared statement
$stmt = $pdo->prepare("SELECT * FROM users WHERE id = ?");
$stmt->execute([$userId]);

// BAD - String concatenation
$query = "SELECT * FROM users WHERE id = " . $userId;  // DON'T DO THIS!
```

---

### 9. CSRF PROTECTION INCOMPLETE
**Status**: ⚠️ PARTIALLY IMPLEMENTED  
**Severity**: HIGH  
**Risk**: Cross-site request forgery attacks  
**Files**:
- ✅ chat_api.php has CSRF checks
- ⚠️ add_employee.php - need to verify
- ⚠️ Other form handlers - need to verify

**Check**: Each form should have:
```php
if ($_SESSION['csrf_token'] === null) {
    $_SESSION['csrf_token'] = bin2hex(random_bytes(32));
}
```

And in form:
```html
<input type="hidden" name="csrf_token" value="<?= $_SESSION['csrf_token'] ?>">
```

---

### 10. NO INPUT VALIDATION MIDDLEWARE
**Status**: ❌ NOT IMPLEMENTED  
**Severity**: HIGH  
**Risk**: Invalid data in database, XSS attacks  
**Files**:
- add_employee.php has some validation
- Other files need centralized validation

**Create**: `validation_middleware.php`
```php
function validateInput($data, $rules) {
    // Central validation logic
    // Apply to all endpoints
}
```

---

## 🟡 MEDIUM PRIORITY ISSUES (FIX WITHIN 2 WEEKS)

### 11. WEAK PASSWORD GENERATION
**Status**: ❌ NOT FIXED  
**Severity**: MEDIUM  
**Risk**: Weak employee passwords  
**Files**:
- add_employee.php (line ~72)

**Current**: 8-char alphanumeric only (~48 bits entropy)  
**Better**: 12+ char with special chars (~100 bits entropy)

**Fix**: Use `generateSecurePassword()` from password_utils.php

---

### 12. DUPLICATE UTILITY FUNCTIONS
**Status**: ❌ NOT FIXED  
**Severity**: MEDIUM  
**Risk**: Maintenance nightmare, inconsistency  
**Files**:
- normalizeName() in: admin_dashboard.php, employee_dashboard.php, add_employee.php
- isValidName() in: same 3 files
- initials() in: admin_dashboard.php, employee_dashboard.php

**Fix**: Create `common_utils.php` and replace all duplicates

**Approx time**: 1 hour

---

### 13. NO ERROR LOGGING
**Status**: ❌ NOT IMPLEMENTED  
**Severity**: MEDIUM  
**Risk**: Impossible to debug production issues  
**Files**:
- All files

**Fix**: Create `error_handler.php` and initialize in each page

**Approx time**: 2-3 hours

---

### 14. WEAK SOCKET.IO AUTHORIZATION
**Status**: ⚠️ PARTIALLY VULNERABLE  
**Severity**: MEDIUM  
**Risk**: Admins can access any room  
**Files**:
- socket-server.js (line ~53)

**Fix**: Improve `canJoinRoom()` function (SECURITY_AND_CODE_FIXES.md)

**Approx time**: 1 hour

---

### 15. NO TRANSACTION HANDLING
**Status**: ❌ NOT IMPLEMENTED  
**Severity**: MEDIUM  
**Risk**: Partial data insertion on errors  
**Files**:
- add_employee.php
- All multi-step operations

**Add to code**:
```php
try {
    $pdo->beginTransaction();
    // ... do operations ...
    $pdo->commit();
} catch (Exception $e) {
    $pdo->rollBack();
    throw $e;
}
```

---

### 16. SOCKET.IO MESSAGES NOT PERSISTED
**Status**: ❌ NOT FIXED  
**Severity**: MEDIUM  
**Risk**: Message loss if server restarts  
**Files**:
- socket-server.js (line ~95)
- chat_api.php

**Issue**: Real-time messages emit via Socket.io but don't save to database!

**Fix**: After emitting, also persist to database:
```javascript
socket.on('message:new', async payload => {
  // 1. Save to database
  await saveMessageToDatabase(payload);
  // 2. Emit to room
  socket.to(room).emit('message:new', payload);
});
```

---

### 17. NO CHARSET CONSISTENCY
**Status**: ⚠️ MIXED CHARSETS  
**Severity**: MEDIUM  
**Risk**: Character encoding issues  
**Files**:
- employee_people table (latin1)
- users table (latin1)
- Most others (utf8mb4)

**Fix**:
```bash
# Run: DATABASE_MIGRATION_CRITICAL.sql (Phase 5)
# Converts all to utf8mb4
```

---

### 18. MISSING DATABASE INDEXES
**Status**: ❌ NOT INDEXED  
**Severity**: MEDIUM  
**Risk**: Slow queries, N+1 problems  
**Files**:
- All tables missing performance indexes

**Missing indexes for**:
- Foreign key lookups (26+ needed)
- Search operations (email, username, etc.)
- Filter operations (status, dates, etc.)

**Fix**:
```bash
# Run: DATABASE_MIGRATION_CRITICAL.sql (Phase 4)
```

---

## 📊 ISSUES MATRIX

| # | Issue | Severity | Time | Files | Status |
|----|-------|----------|------|-------|--------|
| 1 | No PRIMARY KEYs | CRITICAL | 2h | roriri_points_project.sql | ❌ |
| 2 | No FOREIGN KEYs | CRITICAL | 2h | roriri_points_project.sql | ❌ |
| 3 | Plain text passwords | CRITICAL | 3h | add_employee.php, login_handler.php | ❌ |
| 4 | Missing admin_people | CRITICAL | 1h | SQL, login_handler.php | ❌ |
| 5 | File upload vulns | CRITICAL | 3h | profile_photo.php, chat_api.php | ❌ |
| 6 | Duplicate data (2NF) | HIGH | 2h | person, employee_people | ❌ |
| 7 | No indexes | HIGH | 2h | All tables | ❌ |
| 8 | SQL injection | HIGH | 2h | Multiple files | ⚠️ |
| 9 | CSRF incomplete | HIGH | 1h | Form handlers | ⚠️ |
| 10 | No validation | HIGH | 3h | All endpoints | ❌ |
| 11 | Weak passwords | MEDIUM | 1h | add_employee.php | ❌ |
| 12 | Duplicate functions | MEDIUM | 1h | 3 files | ❌ |
| 13 | No logging | MEDIUM | 2h | All files | ❌ |
| 14 | Socket.io authz weak | MEDIUM | 1h | socket-server.js | ⚠️ |
| 15 | No transactions | MEDIUM | 2h | Multi-step ops | ❌ |
| 16 | Messages not persisted | MEDIUM | 2h | socket-server.js | ❌ |
| 17 | Charset mixed | MEDIUM | 1h | Some tables | ⚠️ |
| 18 | No indexes | MEDIUM | 2h | All tables | ❌ |

---

## 🎯 IMPLEMENTATION SEQUENCE

### Day 1: Database Crisis
1. ✅ Backup database
2. Run Phase 1: Add PRIMARY KEYs (30 min)
3. Run Phase 2: Create admin_people (15 min)
4. Run Phase 3: Add FOREIGN KEYs (1 hour)
5. Run Phase 4: Add indexes (1 hour)
6. Run Phase 5: Fix charset (30 min)
7. Run verification queries (30 min)
8. **Test**: Verify all data integrity, no orphans
9. **Total**: 4-5 hours

### Day 2-3: Security Fixes
1. Create password_utils.php
2. Create file_upload_utils.php
3. Update add_employee.php
4. Update login_handler.php
5. Update profile_photo.php
6. Update chat_api.php
7. **Test**: Employee registration, login, file upload
8. **Total**: 6-8 hours

### Day 4: Code Quality
1. Create common_utils.php
2. Consolidate duplicate functions
3. Create error_handler.php
4. Add error logging to all files
5. **Test**: Check logs are written correctly
6. **Total**: 4-5 hours

### Day 5-6: Real-time & Misc
1. Improve socket-server.js
2. Add message persistence
3. Fix remaining issues
4. **Test**: Chat functionality, Socket.io connection
5. **Total**: 6-8 hours

### Day 7: Testing & Documentation
1. Comprehensive testing
2. Load testing
3. Documentation updates
4. **Total**: 4-5 hours

---

## ✅ TESTING CHECKLIST

### Database Tests
- [ ] All tables have PRIMARY KEYs
- [ ] All foreign keys defined
- [ ] No orphaned records
- [ ] Cascade deletes work
- [ ] All indexes created

### Security Tests
- [ ] Passwords hashed with bcrypt
- [ ] Plain text passwords removed
- [ ] File uploads validated
- [ ] CSRF protection on all forms
- [ ] SQL injection tests pass
- [ ] XSS prevention works

### Functionality Tests
- [ ] Employee registration works
- [ ] Employee login works
- [ ] Admin login works
- [ ] Chat messages save
- [ ] File uploads work
- [ ] Profile photos upload
- [ ] Socket.io connects
- [ ] Presence tracking works
- [ ] Message notifications work

### Performance Tests
- [ ] Database queries < 100ms
- [ ] Concurrent users: 50+
- [ ] Message throughput: 100+ msg/sec
- [ ] No N+1 query problems

### Stress Tests
- [ ] Handle 1000 concurrent connections
- [ ] Database connection pooling works
- [ ] No memory leaks
- [ ] Graceful shutdown

---

## 📞 SUPPORT & QUESTIONS

For implementation help:
1. Read COMPREHENSIVE_ANALYSIS_REPORT.md for full details
2. Read SECURITY_AND_CODE_FIXES.md for code examples
3. Review DATABASE_MIGRATION_CRITICAL.sql for SQL
4. Check error logs in /logs/ directory

---

**Report Generated**: June 4, 2026  
**Database Version**: MariaDB 10.11.16  
**PHP Version**: 8.4.21
