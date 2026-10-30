FinderPaws - BRAND NEW BLANK INSTALL (local student project)
===========================================================

THIS ZIP IS THE SOURCE CODE ONLY. No MariaDB database or registered administrator
is packaged. No old posts, messages, notifications, tokens, webcam captures,
SMTP passwords, private keys, or browser accounts are included.

CORE CODE IS PRESERVED: login/registration, dashboard, account settings,
community, camera monitoring, email PINs, and the existing PHP API.

IMPORTANT CHANGES FOR THIS SEPARATE COPY
- The new database is named finderpaws_system_v2 (not the old finderpaws).
- The previous destructive database reset script has been omitted.
- FIRST_TIME_SETUP.ps1 is for a new database ONLY and provisions exactly one
  first administrator AFTER your explicit input; no preset admin password.
- The browser session cleanup marker is different to avoid old local sessions.
- New web server port is 8001 to avoid clashes with the old project on 8000.

YOUR OLD INSTALL WILL NOT BE CHANGED BY THESE FIRST-TIME SCRIPTS.
But always keep the old FinderPaws folder and any SQL/data backups private.

1. Extract the ZIP to Documents\FinderPaws_System, ensuring the folder
   contains router.php and FIRST_TIME_SETUP.ps1 directly (no nested folder).
2. Start the WORKING MariaDB instance you already recovered and verified,
   bound to 127.0.0.1:3306, and keep it running. Do not start the old/broken
   C:\xampp\mysql\data through XAMPP by mistake. You can use a separate
   mysqld console with your known-good my.ini/data directory.
3. From PowerShell:
       cd "$env:USERPROFILE\Documents\FinderPaws_System"
       powershell -ExecutionPolicy Bypass -File .\FIRST_TIME_SETUP.ps1
   This creates the NEW database/schema and prompts YOU for first admin details.
   The admin DOES NOT EXIST until you confirm CREATE. Any second attempt
   to create an administrator is blocked if the database is initialized.
4. To start the website, open ANOTHER PowerShell terminal in the same folder:
       powershell -ExecutionPolicy Bypass -File .\START_FINDERPAWS.ps1
   This pins the blank database and starts PHP on port 8001.
5. First open:
       http://localhost:8001/frontend/email-setup.html
   Enter the admin username/password YOU created and configure/test an SMTP
   email sender. This is required before the admin can verify their own email.
6. Next open:
       http://localhost:8001/frontend/login.html
   Sign in with the new admin credentials. Follow the verification flow to
   send and enter the email PIN, then log in again as the verified admin.
7. Ordinary users can use Create Account after SMTP is configured.

VERIFY INITIAL CONTENT (AFTER running FIRST_TIME_SETUP.ps1):
   & "C:\xampp\mysql\bin\mysql.exe" -h 127.0.0.1 -P 3306 -u root -e "SELECT username,role FROM finderpaws_system_v2.users; SELECT COUNT(*) FROM finderpaws_system_v2.posts;"
Expect only the first admin and zero posts. Before running the script, the new
DB does not exist; after schema creation but before CREATE, user count is zero.

SECURITY:
- Keep the project on localhost only; PHP -S is a development server.
- No preloaded credentials, SMTP settings, key files or captured photos.
- Do not send your passwords, private keys or SQL database backups in chat.
- This is not a production deployment; verify functions and security locally.
- Do not delete your old DB folder, old FinderPaws project or SQL backups.
- The code still requires MariaDB/MySQL and SMTP for registration and email PINs.

TROUBLESHOOT:
- Cannot connect to DB: verify the clean MariaDB port 3306 and its datadir.
- PHP error: use the terminal running PHP -S to read the logged error.
- Administrator email verification: finish SMTP settings first.
- Already initialized: stop; this script does not remove accounts or data.
