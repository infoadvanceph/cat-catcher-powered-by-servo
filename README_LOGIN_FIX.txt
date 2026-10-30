FinderPaws login/session update - 15 October 2026

What was found
The uploaded project still contained the original authentication code.
A reproducible JavaScript failure exists when a dashboard request using an
older token finishes after a newer login: its 401 handler unconditionally
removes the shared browser session, including the newer token. This can
send the newly logged-in dashboard straight back to login.
The ZIP alone does not confirm whether that is the trigger on your laptop.

Changes
- Older failed requests cannot erase a newer login; older tabs reload.
- Login verifies the new token with both account_status and notifications
  before opening the dashboard, and checks that browser storage saved it.
- Invalid login responses stay on login with an explanation.
- Authentication headers are read consistently from standard PHP/Apache
  locations. Missing headers and rejected sessions have distinct error codes.
- Genuine session rejection shows a reason on the login page.
- Authentication requests bypass caching; changed scripts have versioned URLs.
- Account Settings also protects a newer login from delayed responses.

How to use with the existing installation
1. Close ALL FinderPaws tabs so none keep the old JavaScript running.
2. In the terminal running the PHP website server, press Ctrl+C.
   Leave your currently running MariaDB/database window running.
3. Extract this ZIP. Open the extracted FinderPaws_System folder in VS Code.
   Use this updated folder as your project when starting the website.
4. In PowerShell inside that folder, run:
   powershell -ExecutionPolicy Bypass -File .\START_FINDERPAWS.ps1
5. Open http://localhost:8001/frontend/login.html in Chrome.
   Press Ctrl+Shift+R once, then sign in normally.
This update uses the existing configured database and needs no first-time setup.

If login still fails
Send the exact visible error on the login page, including any code such as
AUTH_HEADER_MISSING or AUTH_SESSION_INVALID. Do not send a password or token.
The new checks keep authentication failures visible before dashboard navigation.

Validation performed
- 8 JavaScript regression checks passed, including a reproduction of the
  original older-request bug and verification that the fix preserves login.
- 5 PHP authorization-header resolution checks passed.
- All 15 PHP files passed PHP 8.3 syntax checks.
- Changed JavaScript files passed Node syntax checks.
These are automated logic/syntax checks. Your Windows/XAMPP/MariaDB account
has not been executed here; final confirmation requires trying it locally.
