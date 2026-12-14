@echo off
setlocal
chcp 65001 >nul
cd /d "%~dp0panel" || goto error
set "NOI_DEMO=local-only"
set "PHP_INI_SCAN_DIR="
"..\php\php.exe" -c "..\php\php.ini" -d "extension_dir=..\php\ext" "tools\demo\start.php" || goto error
"..\php\php.exe" -c "..\php\php.ini" -d "extension_dir=..\php\ext" -S 127.0.0.1:18086 -t public "tools\demo\router.php"
if errorlevel 1 goto error
exit /b 0
:error
echo Khong the khoi dong. Hay giai nen toan bo goi va kiem tra DOC-TRUOC.txt.
pause
exit /b 1
