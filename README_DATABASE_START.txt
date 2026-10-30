FINDERPAWS - SEPARATE DATABASE SERVER LAUNCHER

Reason: after fixing the missing datadir, the old MariaDB instance crashes
in parse_user/acl_init while loading account permissions. This launcher tests
a fresh independent instance; it does not claim to recover the old database.

1. Put START_DATABASE.ps1 and START_DATABASE.cmd in the main FinderPaws folder.
2. Ensure MySQL in XAMPP is stopped. Do not run two servers on port 3306.
3. Double-click START_DATABASE.cmd, OR in the VS Code PowerShell terminal run:
     powershell -ExecutionPolicy Bypass -File .\START_DATABASE.ps1
4. On the first run it checks for the XAMPP MariaDB initializer, creates a NEW
   C:\xampp\mysql\data_finderpaws_system_v2 instance and stores its own config.
   Later runs reuse that instance; existing folders without its marker are
   refused. No service is installed and no old data/config is replaced.
5. Wait for ready for connections on port 3306. Keep that terminal/window open.
   If initialization or startup errors, stop here and send the output.
6. In ANOTHER VS Code PowerShell terminal in the main project folder run:
     powershell -ExecutionPolicy Bypass -File .\FIRST_TIME_SETUP.ps1
   This is only for the first initialization of finderpaws_system_v2.
   Follow the NEW/admin details/CREATE prompts. Skip if already initialized.
7. Once admin setup succeeds, run in that project terminal:
     powershell -ExecutionPolicy Bypass -File .\START_FINDERPAWS.ps1
8. Configure the sender at http://localhost:8001/frontend/email-setup.html,
   then verify the new admin email through the login page.

The new server matches the existing local root/no-password config and binds
only to 127.0.0.1. It is for this local demonstration installation.
Do not press MySQL Start in XAMPP while this launcher is running. The XAMPP
button still starts the original instance; use START_DATABASE for FinderPaws.
The old C:\xampp\mysql\data, its ibdata1, logs, and databases stay in place.
Old records are not imported into this new independent server.
No project code or my.ini has to be manually edited for this launcher.

Validation: initializer behavior/options were checked against MariaDB 10.4.32
source and official Windows initialization docs. Guards and packaging were
reviewed locally. Windows/MariaDB execution must be verified on your computer.
