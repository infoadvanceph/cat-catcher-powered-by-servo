FinderPaws_System - UPDATED PROJECT

WHAT IS INCLUDED
- Font Awesome Free 6.7.2 logos and icons for login, dashboard, navigation,
  search, notifications, friend requests, posts/comments, private messages,
  account settings, email setup, and monitoring/capture controls.
- Font Awesome CSS and webfonts are in assets/vendor/fontawesome. These UI
  icons load locally; no CDN, internet connection or Font Awesome Kit is needed.
  Other existing features (email delivery, maps, model downloads) can still
  require internet. The icon update does not change those dependencies.
- Uploaded profile pictures, random cat PNGs, user messages and posts remain
  supported. Legacy default emoji avatars display a Font Awesome cat icon.
- The frontend landing page remains frontend/dashboard.html. Root index.html,
  authentication redirects and account/monitoring links retain the earlier fixes.
- Expanded Edit Profile, content-fitting chat bubbles, and user-name search
  suggestions from the previous version are preserved.
- The four database configuration/initialization files now use
  finderpaws_system_v2, matching the steps discussed in this conversation.
  This selects a separate fresh database; it does not repair or recover the
  old finderpaws_blank_v1 database.

WHERE TO PUT IT
1. Stop the PHP website server with Ctrl+C.
2. Back up the existing project folder.
3. Extract this ZIP into a project folder named FinderPaws_System, or merge
   the files into your existing project. Include the complete assets folder.
   Keep your existing backend/mail.config.php, private storage files and
   captured photos when updating an installation that already has them.
4. If an old frontend/index.html remains from an earlier version, remove that
   obsolete frontend page after backing up. Keep the root index.html and
   monitoring/index.html.
5. Keep your currently working MariaDB/MySQL instance running on port 3306.
   Do not delete or replace database data folders, ibdata1 or log files.

START AN ALREADY CONFIGURED finderpaws_system_v2 DATABASE
In VS Code: Terminal -> New Terminal -> PowerShell, at the project root:
  powershell -ExecutionPolicy Bypass -File .\START_FINDERPAWS.ps1
Keep the terminal open and visit http://localhost:8001/.
Hard refresh with Ctrl+F5 after copying the update.

ONLY IF finderpaws_system_v2 HAS NOT BEEN INITIALIZED
In the PowerShell terminal at the project root:
  powershell -ExecutionPolicy Bypass -File .\FIRST_TIME_SETUP.ps1
Follow the prompts to create your first administrator. Do not continue if the
script reports an error. After setup succeeds, use START_FINDERPAWS.ps1.
Configure the email sender at http://localhost:8001/frontend/email-setup.html,
then verify the administrator email through the login page.
Do not rerun first-time setup when your database already contains an admin.

CODE ORGANIZATION
assets/icons.js: shared allowlisted icon markup and safe icon/text labels.
assets/icons.css: shared icon sizing and appearance.
assets/vendor/fontawesome: official CSS, webfonts and license.
frontend/dashboard.js: icon states, legacy avatar display, and dashboard UI.
monitoring/camera.js: capture-button and gallery icon states.

VALIDATION
See VALIDATION.txt for completed checks and runtime limitations.
Font Awesome license is included in assets/vendor/fontawesome/LICENSE.txt.
