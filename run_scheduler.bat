@echo off
cd /d C:\inetpub\wwwroot\Projects\UAT\BizModule

echo ===== SCHEDULER DIAGNOSTICS ===== >> scheduler_test.log
whoami >> scheduler_test.log
C:\php-8.1.23-Win32-vs16-x64\php.exe -v >> scheduler_test.log
C:\php-8.1.23-Win32-vs16-x64\php.exe -m >> scheduler_test.log
echo ===== END DIAGNOSTICS ===== >> scheduler_test.log

C:\php-8.1.23-Win32-vs16-x64\php.exe artisan schedule:run >> scheduler_test.log 2>&1