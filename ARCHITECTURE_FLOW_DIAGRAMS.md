# ARCHITECTURE & DATA FLOW DIAGRAMS

## 1. COMPLETE SYSTEM ARCHITECTURE

```
┌─────────────────────────────────────────────────────────────────────────┐
│                         CLIENT LAYER                                   │
├─────────────────────────────────────────────────────────────────────────┤
│                                                                          │
│  ┌──────────────────┐  ┌──────────────────┐  ┌──────────────────┐     │
│  │   Login Page     │  │  Admin Dashboard │  │ Employee Dashboard│     │
│  │  (login.php)     │  │(admin_dashboard) │  │(employee_dashbrd)│     │
│  └────────┬─────────┘  └────────┬─────────┘  └────────┬─────────┘     │
│           │                     │                     │                │
│           └─────────────────────┼─────────────────────┘                │
│                                 │                                      │
│                        ┌────────▼────────┐                             │
│                        │  Browser/Client │                             │
│                        │  (HTML/JS/CSS)  │                             │
│                        └────────┬────────┘                             │
│                                 │                                      │
└─────────────────────────────────┼──────────────────────────────────────┘
                                  │
                    ┌─────────────┴──────────────┐
                    │ HTTP/HTTPS Requests        │
                    │ WebSocket Connection       │
                    └─────────────┬──────────────┘
                                  │
┌─────────────────────────────────▼──────────────────────────────────────┐
│                         WEB SERVER LAYER                               │
├─────────────────────────────────────────────────────────────────────────┤
│  Apache/XAMPP                                                          │
│                                                                         │
│  ┌──────────────────────────────────────────────────────────────────┐ │
│  │  PHP Pages (Server-side)                                        │ │
│  │                                                                  │ │
│  │  ┌────────────────────────────────────────────────────────┐   │ │
│  │  │ Entry Points                                           │   │ │
│  │  ├────────────────────────────────────────────────────────┤   │ │
│  │  │  - login.php         (Public - No Auth)               │   │ │
│  │  │  - login_handler.php (Auth Logic)                     │   │ │
│  │  │  - admin_dashboard.php (Admin Only)                   │   │ │
│  │  │  - employee_dashboard.php (Employee Only)             │   │ │
│  │  │  - add_employee.php (Admin Only)                      │   │ │
│  │  │  - chat_api.php (REST API for Chat)                   │   │ │
│  │  │  - logout.php (Destroy Session)                       │   │ │
│  │  └────────────────────────────────────────────────────────┘   │ │
│  │                                                                  │ │
│  │  ┌────────────────────────────────────────────────────────┐   │ │
│  │  │ Middleware & Utilities                                 │   │ │
│  │  ├────────────────────────────────────────────────────────┤   │ │
│  │  │  - auth_guard.php (Session Verification)              │   │ │
│  │  │  - db.php (Database Connection)                       │   │ │
│  │  │  - profile_photo.php (File Upload Handler)            │   │ │
│  │  │  - chat_schema.php (Chat Table Creation)              │   │ │
│  │  │  - sprint_config.php (Sprint Configuration)           │   │ │
│  │  └────────────────────────────────────────────────────────┘   │ │
│  └──────────────────────────────────────────────────────────────────┘ │
│                                                                         │
└──────────────────────────────────┬──────────────────────────────────────┘
                                   │
                   ┌───────────────┼───────────────┐
                   │               │               │
        ┌──────────▼──────┐ ┌─────▼──────┐ ┌────▼────────┐
        │ MySQL Database │ │ File System│ │ Node.js     │
        │ (PDO)          │ │ /uploads   │ │ Socket.io   │
        └────────────────┘ └────────────┘ └─────────────┘
                                               (Port 3001)
```

---

## 2. DATABASE RELATIONSHIP DIAGRAM

```
┌────────────────────────────────────────────────────────────────────────┐
│                         CORE USER TABLES                              │
└────────────────────────────────────────────────────────────────────────┘

                    ┌──────────────┐
                    │   PERSON     │  (Primary user table)
                    │ (id, name,   │
                    │  email, ...) │
                    └──────┬───────┘
                           │ 1:1
        ┌──────────────────┼──────────────────┐
        │                  │                  │
        │ 1:1              │ 1:1              │
   ┌────▼──────────┐  ┌────▼──────────┐  ┌──▼────────────────┐
   │ ADMIN_PEOPLE  │  │EMPLOYEE_PROF. │  │ (EMPLOYEE_PEOPLE  │
   │ (id, user,    │  │(person_id,    │  │  - SHOULD DELETE) │
   │  pass_hash)   │  │ user_id,...)  │  └────────────────────┘
   └────────────────  └────┬──────────┘
                           │ 1:N
                           │
    ┌──────────────────────┼──────────────────────┐
    │                      │                      │
    │ N:1                  │ N:1                  │
┌───▼──────────────┐  ┌────▼───────────┐  ┌────▼──────────────┐
│ PERSON_ROLE      │  │ ASSIGNMENTS    │  │ PERSONAL_CHATS   │
│ (person_id,      │  │ (id, project,  │  │ (id, admin_id,   │
│  role_id) N:1    │  │  employee_id)  │  │  employee_id)    │
└──────┬───────────┘  └────┬───────────┘  └────┬──────────────┘
       │ N:M                │ N:1               │ N:1
       │                    │                   │
    ┌──▼────┐          ┌────▼─────────┐   ┌────▼────────────────┐
    │ ROLE  │          │ PROJECTS     │   │ PERSONAL_MESSAGES  │
    │ (id,  │          │ (id, name,   │   │ (id, chat_id,      │
    │ name) │          │  status)     │   │  sender_id, body)  │
    └───────┘          └────┬─────────┘   └────────────────────┘
                            │ 1:N
                            │
                  ┌─────────┼─────────┐
                  │         │         │
                  │ 1:N     │ 1:N     │ 1:N
            ┌────▼────┐ ┌──▼──────┐ ┌┴───────────────┐
            │PROJECT  │ │CHAT_    │ │PROJECT_AMOUNT │
            │_DETAILS │ │GROUPS   │ │(project_id,   │
            │(project │ │(id,     │ │ quotation)    │
            │_id, ...) │ │project_ │ └────────────────┘
            └────┬────┘ │id, ...)│
                 │      └──┬────────┘
                 │ 1:N     │ 1:N
                 │         │
            ┌────▼──────┐ ┌┴───────────────┐
            │ CLIENTS   │ │GROUP_MESSAGES │
            │(id, name, │ │(id, group_id, │
            │ email)    │ │ sender_id)    │
            └───────────┘ └────┬──────────┘
                               │ 1:N
                               │
                        ┌──────▼──────────┐
                        │ NOTIFICATIONS   │
                        │ (id, user_id,   │
                        │  notification_  │
                        │  type, body)    │
                        └─────────────────┘


┌────────────────────────────────────────────────────────────────────────┐
│                         SPRINT/TASK TABLES                            │
└────────────────────────────────────────────────────────────────────────┘

         1:N              1:N                1:N
    ┌────────────┐  ┌─────────────┐  ┌──────────────┐
    │SPRINT_     │  │SPRINT_      │  │PROJECT_      │
    │TASKS       │  │TASK_LEVELS  │  │MODULES       │
    │(id, name)  │──(id,task_id)──  │(id, project_ │
    └────────────┘  └──────┬──────┘  │ id, module)  │
                           │         └────────┬─────┘
                           │ 1:N             │ 1:N
                    ┌──────▼────────────┐   │
                    │SPRINT_PROJECT_    │   │ N:1
                    │CONFIG_LEVELS      │   │
                    │(id, points,       │   │
                    │ amount, incentive)│   │
                    └────────┬──────────┘   │
                             │ 1:N          │
                      ┌──────▼───────────┐  │
                      │SPRINT_PROJECT_   │  │
                      │LEVEL_MEMBERS     │  │
                      │(id, employee_id) │  │
                      └───────────────────┘  │
                                             │
                        ┌────────────────────┘
                        │ 1:N
                        │
           ┌────────────▼──────────┐
           │SPRINT_PROJECT_        │
           │CONFIGS               │
           │(id, project_id,       │
           │ project_module_id)    │
           └───────────────────────┘

```

---

## 3. AUTHENTICATION FLOW

```
USER → LOGIN PAGE
   │
   ├─ Form Submit (user_id, password)
   │
   ▼
login_handler.php
   │
   ├─ POST Method Check ✓
   │
   ├─ Input Sanitization
   │  ├─ Trim user_id
   │  └─ Trim password
   │
   ├─ Basic Validation
   │  ├─ user_id not empty? → Redirect if empty
   │  └─ password not empty? → Redirect if empty
   │
   ├─ Try Admin Authentication
   │  │
   │  ├─ Query DB:
   │  │  SELECT ap.id, ap.password_hash
   │  │  FROM admin_people ap
   │  │  INNER JOIN person_role pr ON ...
   │  │  WHERE ap.username = ?
   │  │
   │  ├─ password_verify(plain, hash)?
   │  │  ├─ YES → Set $_SESSION['role'] = 'admin'
   │  │  │        Set $_SESSION['user_id'] = ap.id
   │  │  │        Redirect to admin_dashboard.php ✓
   │  │  │
   │  │  └─ NO → Continue to employee check
   │  │
   │  └─ Admin not found → Continue to employee check
   │
   ├─ Try Employee Authentication
   │  │
   │  ├─ Query DB:
   │  │  SELECT ep.id, ep.password_hash
   │  │  FROM employee_profile ep
   │  │  INNER JOIN person_role pr ON ...
   │  │  WHERE ep.user_id = ?
   │  │
   │  ├─ password_verify(plain, hash)?
   │  │  ├─ YES → Set $_SESSION['role'] = 'employee'
   │  │  │        Set $_SESSION['user_id'] = ep.id
   │  │  │        Redirect to employee_dashboard.php ✓
   │  │  │
   │  │  └─ NO → Continue
   │  │
   │  └─ Employee not found → Continue
   │
   └─ Both failed → Redirect to login.php?error=Invalid%20Credentials ✗


PROTECTED PAGE FLOW:
  ├─ auth_guard.php included
  ├─ session_start()
  ├─ Check $_SESSION['user_id'] exists?
  │  ├─ YES → Continue ✓
  │  └─ NO → Redirect to login.php ✗
  │
  └─ Check $_SESSION['role'] correct for page?
     ├─ admin_dashboard.php → 'admin' required
     ├─ employee_dashboard.php → 'employee' required
     └─ Other pages → No role check
```

---

## 4. EMPLOYEE REGISTRATION FLOW

```
ADMIN → Add Employee Page
   │
   ├─ Form Submit (name, email, phone, etc.)
   │
   ▼
add_employee.php
   │
   ├─ Auth Check: $_SESSION['role'] === 'admin'? → Redirect if not ✓
   │
   ├─ POST Check ✓
   │
   ├─ Input Sanitization
   │  ├─ normalizeName($name)
   │  ├─ normalizeIndianMobile($phone)
   │  ├─ validateEmail($email)
   │  └─ validateDates(...)
   │
   ├─ Validation
   │  ├─ isValidName($name)? → Error if invalid
   │  ├─ isValidPhone($phone)? → Error if invalid
   │  ├─ isValidEmail($email)? → Error if invalid
   │  ├─ Blood group in whitelist? → Error if not
   │  ├─ Employee status in whitelist? → Error if not
   │  └─ Dates valid? → Error if not
   │
   ├─ Generate Credentials
   │  ├─ Generate user_id: "EMP-XXXX" (auto-incremented)
   │  ├─ Generate temp password: 8 chars (❌ WEAK - should be 12+)
   │  └─ Hash password: password_hash($plain, PASSWORD_BCRYPT)
   │
   ├─ Upload Profile Photo (if provided)
   │  ├─ Check file size < 10MB → Error if over
   │  ├─ Validate MIME type → Error if invalid
   │  └─ Move to /uploads/profile_photos/
   │
   ├─ Database Insert (❌ NO TRANSACTIONS - RISKY!)
   │  │
   │  ├─ Insert into PERSON
   │  │  │
   │  │  ├─ name, email, phone, address
   │  │  ├─ profile_photo path
   │  │  ├─ password_hash (from hashing)
   │  │  ├─ status = 'active'
   │  │  └─ created_at = NOW()
   │  │     ⚠️ If fails here, inconsistent state!
   │  │
   │  ├─ Get person_id from lastInsertId()
   │  │
   │  ├─ Insert into EMPLOYEE_PROFILE
   │  │  │
   │  │  ├─ person_id (FK to person.id)
   │  │  ├─ user_id, personal_email
   │  │  ├─ blood_group, marital_status
   │  │  ├─ date_of_birth, joining_date
   │  │  ├─ coins = 0
   │  │  ├─ employee_status
   │  │  ├─ status = 'active'
   │  │  └─ created_at = NOW()
   │  │     ⚠️ If fails here, person record orphaned!
   │  │
   │  ├─ Insert into PERSON_ROLE
   │  │  │
   │  │  ├─ person_id (FK to person.id)
   │  │  ├─ role_id = 2 (Employee role)
   │  │  └─ status = 'active'
   │  │     ⚠️ If fails here, employee has no role!
   │  │
   │  └─ ❌ NO FK CONSTRAINTS - no automatic validation!
   │
   ├─ Send Credentials Email (TODO)
   │  ├─ Subject: "Welcome to Roriri Points System"
   │  ├─ To: company email
   │  ├─ Include: user_id, temp password
   │  └─ Request: Change password on first login
   │
   └─ Redirect with Success Message ✓


⚠️ ISSUES:
 1. No transaction handling → Partial data on error
 2. No FK constraints → Orphaned records possible
 3. Weak password generation → Only 8 chars
 4. Plain password stored → Later removed but risky
 5. No rate limiting → Could spam employee creation
 6. No audit logging → Can't track who created employee
```

---

## 5. CHAT MESSAGE FLOW (Problems Highlighted)

```
USER SENDS MESSAGE:

┌─────────────────────────────────────┐
│ Browser (chat_app.js)               │
│                                     │
│ 1. User types message               │
│ 2. User clicks Send                 │
│ 3. Socket.io emits 'message:new'   │
│    Payload: {room, message, ...}    │
└──────────┬──────────────────────────┘
           │
           │ WebSocket
           ▼
    ┌─────────────────────────────────┐
    │ socket-server.js (Node.js)      │
    │ (Port 3001)                     │
    │                                 │
    │ socket.on('message:new')        │
    │ ├─ Verify room access ✓         │
    │ └─ Emit to room ✓               │
    │                                 │
    │ ❌ PROBLEM: NOT SAVED TO DB!    │
    │    Message only in memory       │
    │    Lost if server restarts!     │
    └─────────────────────────────────┘
           │
           │ Emit to all in room
           ▼
┌─────────────────────────────────────┐
│ Other Clients                       │
│                                     │
│ socket.on('message:new')            │
│ ├─ Display message in UI ✓          │
│ └─ Update DOM                       │
└─────────────────────────────────────┘


ALTERNATIVE: HTTP API (WORKS BUT SLOWER):

┌─────────────────────────────────────┐
│ Browser (Ajax/Fetch)                │
│                                     │
│ POST /chat_api.php?action=send      │
│ Payload: message data               │
└──────────┬──────────────────────────┘
           │ HTTP POST
           ▼
    ┌─────────────────────────────────┐
    │ chat_api.php                    │
    │                                 │
    │ ✓ Validate CSRF token           │
    │ ✓ Get current user              │
    │ ✓ INSERT into group_messages    │
    │ ✓ INSERT into personal_messages │
    │ ✓ Create notifications          │
    │ ✓ Return JSON response          │
    │                                 │
    │ ✓ DATA IS SAVED TO DB           │
    │ ✓ Persistent and recoverable    │
    └──────────┬──────────────────────┘
               │ JSON Response
               ▼
┌─────────────────────────────────────┐
│ Browser                             │
│                                     │
│ ✓ Display message                   │
│ ✓ Update UI                         │
└─────────────────────────────────────┘


❌ CURRENT DESIGN ISSUES:
  1. Real-time (Socket.io) NOT persistent
  2. HTTP API is slow but saves data
  3. Messages could be lost during server restart
  4. Notifications created by HTTP but not Socket.io
  5. Message editing/deletion inconsistent
  6. No delivery confirmation

✅ SOLUTION:
  Hybrid approach:
  1. Save to DB first (via API)
  2. Then emit via Socket.io for real-time
  3. Or emit immediately via Socket.io
  4. Then async save to DB
```

---

## 6. CURRENT vs RECOMMENDED DATABASE SCHEMA

### CURRENT (PROBLEMATIC):

```
CURRENT:
├─ person (Auth & Base User)
│  ├─ id, name, email, phone, address
│  ├─ profile_photo, password_hash
│  └─ created_at, status
│
├─ employee_profile (Employee Details)
│  ├─ person_id (should be PK)
│  ├─ user_id, personal_email
│  ├─ blood_group, marital_status
│  ├─ date_of_birth, joining_date
│  ├─ coins
│  └─ employee_status
│
└─ employee_people (REDUNDANT - DUPLICATE)
   ├─ id (no PK!)
   ├─ name (DUPLICATE OF person.name)
   ├─ email (DUPLICATE OF person.email)
   ├─ phone (DUPLICATE OF person.phone)
   ├─ address (DUPLICATE OF person.address)
   ├─ profile_photo (DUPLICATE)
   ├─ password_hash (DUPLICATE)
   ├─ plain_password (❌ SECURITY RISK)
   ├─ coins (DUPLICATE of employee_profile.coins)
   └─ employee_status (DUPLICATE)

❌ PROBLEMS:
  - 3 tables for same data (violates 2NF/3NF)
  - Update anomalies (update name in one table)
  - Data could diverge across tables
  - Plain text passwords
  - Confusing for developers
```

### RECOMMENDED:

```
RECOMMENDED:
├─ person (Base User - NO DUPLICATES)
│  ├─ id ← PRIMARY KEY
│  ├─ name, email, phone, address
│  ├─ profile_photo, password_hash
│  ├─ created_at, status
│  └─ FK person_role
│
├─ admin_people (Admin-specific - 1:1 with person)
│  ├─ id ← PRIMARY KEY (FK to person)
│  ├─ username ← UNIQUE
│  ├─ status
│  └─ created_at
│
├─ employee_profile (Employee-specific - 1:1 with person)
│  ├─ person_id ← PRIMARY KEY (FK to person)
│  ├─ user_id ← UNIQUE
│  ├─ personal_email
│  ├─ blood_group, marital_status
│  ├─ date_of_birth, joining_date
│  ├─ coins, employee_status
│  └─ status
│
└─ DELETE: employee_people (entirely - redundant)

✅ BENEFITS:
  - Each table has clear PRIMARY KEY
  - No duplicate data (normalized)
  - No update anomalies
  - Consistent across tables
  - Easier to maintain
  - Better performance
```

---

## 7. REQUEST/RESPONSE FLOW - Chat API

```
REQUEST:
┌──────────────────────────────────────────┐
│ POST /chat_api.php                       │
├──────────────────────────────────────────┤
│ Headers:                                 │
│   Content-Type: application/x-www-form  │
│   X-CSRF-TOKEN: <csrf_token>            │
│                                          │
│ Body:                                    │
│   action=send_message                    │
│   chat_id=1                              │
│   body=Hello world                       │
│   csrf_token=<token>                     │
└──────────────────────────────────────────┘
           │
           ▼ (Processed by chat_api.php)
┌──────────────────────────────────────────┐
│ 1. auth_guard.php                        │
│    ├─ session_start()                    │
│    ├─ Check $_SESSION['user_id']         │
│    └─ Redirect if not authenticated ✗    │
│                                          │
│ 2. db.php                                │
│    ├─ Create PDO connection              │
│    └─ Set error mode to exception        │
│                                          │
│ 3. chat_schema.php                       │
│    ├─ ensureChatTables($pdo)            │
│    └─ Create missing tables if needed    │
│                                          │
│ 4. chatCurrentUser($pdo)                 │
│    ├─ Query person table for user        │
│    └─ Validate role is admin/employee    │
│                                          │
│ 5. CSRF Token Validation ✓               │
│    ├─ hash_equals(token_session,         │
│    │              token_request)         │
│    └─ Return 403 Forbidden if mismatch   │
│                                          │
│ 6. Message Validation                    │
│    ├─ Check message not empty            │
│    └─ Sanitize input                     │
│                                          │
│ 7. Database Insert                       │
│    ├─ INSERT INTO personal_messages      │
│    │  (chat_id, sender_id, body, ...)    │
│    └─ Get lastInsertId() for new message │
│                                          │
│ 8. Notification Creation                 │
│    ├─ INSERT INTO notifications          │
│    │  (user_id, actor_id, body, ...)     │
│    └─ Notify recipient of message        │
│                                          │
│ 9. Response                              │
│    ├─ Set header Content-Type: JSON      │
│    └─ echo json_encode([...])            │
└──────────────────────────────────────────┘
           │
           ▼ Response sent to client
┌──────────────────────────────────────────┐
│ HTTP 200 OK                              │
├──────────────────────────────────────────┤
│ Content-Type: application/json           │
│                                          │
│ {                                        │
│   "ok": true,                            │
│   "message_id": 123,                     │
│   "sender": {                            │
│     "id": 1,                             │
│     "name": "Admin User",                │
│     "role": "admin"                      │
│   },                                     │
│   "body": "Hello world",                 │
│   "created_at": "2026-06-04 10:30:00"    │
│ }                                        │
└──────────────────────────────────────────┘
           │
           ▼ (Processed by JavaScript)
┌──────────────────────────────────────────┐
│ 1. Check response.ok === true            │
│ 2. Add message to UI chat view           │
│ 3. Update last message timestamp         │
│ 4. Clear input field                     │
│ 5. Emit socket.io 'message:new' for     │
│    real-time notification to others      │
└──────────────────────────────────────────┘
```

---

## 8. SESSION LIFECYCLE

```
LOGIN:
  Session Created: session_start()
  ├─ Set $_SESSION['user_id'] = 1
  ├─ Set $_SESSION['role'] = 'admin'
  ├─ Set $_SESSION['username'] = 'admin'
  └─ Set $_SESSION['csrf_token'] = bin2hex(random_bytes(32))

     Session stored in: /path/to/sess_<sessionid>
     (File-based by default)

DURING NAVIGATION:
  Each page:
  ├─ session_start()
  ├─ auth_guard.php checks:
  │  ├─ $_SESSION['user_id'] exists?
  │  ├─ $_SESSION['role'] exists?
  │  └─ Redirect to login if not
  ├─ Generate new CSRF token if needed
  └─ Page loads with authenticated user

TIMEOUT:
  ├─ php.ini: session.gc_maxlifetime = 1440 (24 min)
  ├─ On any page load:
  │  ├─ Check if session file > 24 min old
  │  ├─ If yes, delete session file
  │  └─ $_SESSION is empty
  └─ On next page load:
     ├─ auth_guard.php checks fail
     └─ Redirect to login.php

LOGOUT (/logout.php):
  ├─ session_destroy()
  ├─ $_SESSION cleared
  └─ Redirect to login.php

PARALLEL SESSIONS (Different Browsers):
  ├─ Browser 1: PHPSESSID=abc123 (Admin Session)
  ├─ Browser 2: PHPSESSID=xyz789 (Employee Session)
  ├─ Browser 3: PHPSESSID=qwe456 (Expired Session)
  │
  └─ Each has independent session file on server
```

---

**Diagram Generated**: June 4, 2026  
**System**: Roriri Points Management System  
**Database**: MariaDB 10.11
