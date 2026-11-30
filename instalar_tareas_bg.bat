@echo off
:: ============================================================
:: CAJA4U (SISTEMA POS) - Registrador de Tareas en Segundo Plano
:: Ejecutar COMO ADMINISTRADOR
:: Registra e inicia: Reverb (WebSockets), Queue Worker y Scheduler
:: ============================================================
setlocal enabledelayedexpansion

:: Detectar dinamicamente la ruta actual (portable)
set "BACKEND_DIR=%~dp0"
if "%BACKEND_DIR:~-1%"=="\" set "BACKEND_DIR=%BACKEND_DIR:~0,-1%"

:: Resolver la ruta canonica de Laragon (3 niveles arriba de pos-backend) sin "..\.."
for %%I in ("%BACKEND_DIR%\..\..\..") do set "LARAGON_ROOT=%%~fI"

:: Detectar version activa de PHP desde laragon.ini -> bin\php\php-* -> php.exe
set "CUR_SEC="
set "INI_PHP_VER="
if exist "%LARAGON_ROOT%\usr\laragon.ini" (
    for /f "usebackq tokens=1,* delims==" %%A in ("%LARAGON_ROOT%\usr\laragon.ini") do (
        set "LINE_A=%%A"
        set "LINE_A=!LINE_A: =!"
        if "!LINE_A:~0,1!"=="[" (
            set "CUR_SEC=!LINE_A!"
        ) else if /i "!LINE_A!"=="Version" (
            set "VAL_B=%%B"
            for /f "tokens=* delims= " %%V in ("!VAL_B!") do set "VAL_B=%%V"
            if /i "!CUR_SEC!"=="[php]" set "INI_PHP_VER=!VAL_B!"
        )
    )
)

set "PHP_EXE="
if defined INI_PHP_VER (
    if exist "%LARAGON_ROOT%\bin\php\!INI_PHP_VER!\php-win.exe" (
        set "PHP_EXE=%LARAGON_ROOT%\bin\php\!INI_PHP_VER!\php-win.exe"
    ) else if exist "%LARAGON_ROOT%\bin\php\!INI_PHP_VER!\php.exe" (
        set "PHP_EXE=%LARAGON_ROOT%\bin\php\!INI_PHP_VER!\php.exe"
    )
)
if not defined PHP_EXE (
    for /d %%D in ("%LARAGON_ROOT%\bin\php\php-*") do (
        if exist "%%~fD\php-win.exe" (
            set "PHP_EXE=%%~fD\php-win.exe"
        ) else if exist "%%~fD\php.exe" (
            set "PHP_EXE=%%~fD\php.exe"
        )
    )
)

set "ARTISAN=%BACKEND_DIR%\artisan"

echo [Caja4U] Registrando tareas de segundo plano...
echo Ruta Backend: %BACKEND_DIR%
echo Ruta PHP: %PHP_EXE%

:: Detener instancias previas de php-win.exe para liberar puertos y codigo viejo
taskkill /F /IM php-win.exe /T >nul 2>&1

schtasks /delete /tn "SistemaPOS_Reverb" /f >nul 2>&1
schtasks /delete /tn "SistemaPOS_Schedule" /f >nul 2>&1
schtasks /delete /tn "SistemaPOS_Queue" /f >nul 2>&1

set "EXIT_CODE=0"

schtasks /create /tn "SistemaPOS_Reverb" /tr "\"%PHP_EXE%\" \"%ARTISAN%\" reverb:start --no-interaction" /sc ONLOGON /delay 0000:30 /ru "SYSTEM" /rl HIGHEST /f
if !errorlevel!==0 (
    echo [OK] Tarea SistemaPOS_Reverb creada.
) else (
    echo [ERROR] Fallo SistemaPOS_Reverb - Correr como Admin
    set "EXIT_CODE=1"
)

schtasks /create /tn "SistemaPOS_Schedule" /tr "\"%PHP_EXE%\" \"%ARTISAN%\" schedule:run --no-interaction" /sc MINUTE /mo 1 /ru "SYSTEM" /rl HIGHEST /f
if !errorlevel!==0 (
    echo [OK] Tarea SistemaPOS_Schedule creada para correr cada minuto.
) else (
    echo [ERROR] Fallo SistemaPOS_Schedule - Correr como Admin
    set "EXIT_CODE=1"
)

schtasks /create /tn "SistemaPOS_Queue" /tr "\"%PHP_EXE%\" \"%ARTISAN%\" queue:work --tries=3 --timeout=90 --no-interaction" /sc ONLOGON /delay 0000:30 /ru "SYSTEM" /rl HIGHEST /f
if !errorlevel!==0 (
    echo [OK] Tarea SistemaPOS_Queue creada.
) else (
    echo [ERROR] Fallo SistemaPOS_Queue - Correr como Admin
    set "EXIT_CODE=1"
)

:: Blindar configuracion de las tareas (permitir en notebooks con bateria, sin limite de 72hs y auto-reinicio cada 1 min si MySQL tarda en arrancar)
powershell -NoProfile -NonInteractive -ExecutionPolicy Bypass -Command "$ErrorActionPreference='SilentlyContinue'; $s = New-ScheduledTaskSettingsSet -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -ExecutionTimeLimit ([TimeSpan]::Zero) -RestartCount 999 -RestartInterval (New-TimeSpan -Minutes 1); Set-ScheduledTask -TaskName 'SistemaPOS_Reverb' -Settings $s | Out-Null; Set-ScheduledTask -TaskName 'SistemaPOS_Queue' -Settings $s | Out-Null; Set-ScheduledTask -TaskName 'SistemaPOS_Schedule' -Settings $s | Out-Null" >nul 2>&1

:: Asegurar que Laragon inicie UNA SOLA VEZ con Windows (unica fuente de verdad: HKLM Run 64-bit)
reg add "HKLM\SOFTWARE\Microsoft\Windows\CurrentVersion\Run" /v "Laragon" /t REG_SZ /d "\"%LARAGON_ROOT%\laragon.exe\"" /f /reg:64 >nul 2>&1
reg delete "HKLM\SOFTWARE\WOW6432Node\Microsoft\Windows\CurrentVersion\Run" /v "Laragon" /f >nul 2>&1
reg delete "HKCU\SOFTWARE\Microsoft\Windows\CurrentVersion\Run" /v "Laragon" /f >nul 2>&1
for /f "delims=" %%S in ('reg query HKU 2^>nul ^| findstr /R /C:"^HKEY_USERS\\S-1-5-21-" ^| findstr /V /I "_Classes"') do (
    reg delete "%%S\Software\Microsoft\Windows\CurrentVersion\Run" /v "Laragon" /f >nul 2>&1
)

:: Eliminar accesos directos legados laragon.lnk en Startup global y de todos los perfiles de usuario (evita doble apertura)
if exist "%ProgramData%\Microsoft\Windows\Start Menu\Programs\StartUp\laragon.lnk" (
    del /f /q "%ProgramData%\Microsoft\Windows\Start Menu\Programs\StartUp\laragon.lnk" >nul 2>&1
)
for /d %%U in ("C:\Users\*") do (
    if exist "%%~fU\AppData\Roaming\Microsoft\Windows\Start Menu\Programs\Startup\laragon.lnk" (
        del /f /q "%%~fU\AppData\Roaming\Microsoft\Windows\Start Menu\Programs\Startup\laragon.lnk" >nul 2>&1
    )
)

:: Sincronizar RunAtStartup=0 y FirstRun=0 en laragon.ini preservando intactas las versiones PHP/MySQL/Apache del cliente
if exist "%LARAGON_ROOT%\usr\laragon.ini" (
    powershell -NoProfile -NonInteractive -ExecutionPolicy Bypass -Command "$ErrorActionPreference='SilentlyContinue'; $p = '%LARAGON_ROOT%\usr\laragon.ini'; $raw = [System.IO.File]::ReadAllText($p); if ($raw -match '(?im)^[ \t]*RunAtStartup[ \t]*=') { $raw = [regex]::Replace($raw, '(?im)^([ \t]*RunAtStartup[ \t]*=)[^\r\n]*', '${1}0') } elseif ($raw -match '(?im)^\[preferences\]\r?\n') { $raw = [regex]::Replace($raw, '(?im)^(\[preferences\]\r?\n)', '${1}RunAtStartup=0' + [Environment]::NewLine) }; if ($raw -match '(?im)^[ \t]*FirstRun[ \t]*=') { $raw = [regex]::Replace($raw, '(?im)^([ \t]*FirstRun[ \t]*=)[^\r\n]*', '${1}0') } elseif ($raw -match '(?im)^\[preferences\]\r?\n') { $raw = [regex]::Replace($raw, '(?im)^(\[preferences\]\r?\n)', '${1}FirstRun=0' + [Environment]::NewLine) }; [System.IO.File]::WriteAllText($p, $raw, (New-Object System.Text.UTF8Encoding($false)))" >nul 2>&1
)

echo.
echo Abriendo puerto 8080 en el Firewall de Windows para WebSockets locales...
netsh advfirewall firewall delete rule name="Sistema POS - WebSockets" >nul 2>&1
netsh advfirewall firewall add rule name="Sistema POS - WebSockets" dir=in action=allow protocol=TCP localport=8080 >nul 2>&1
if %errorlevel%==0 (echo [OK] Puerto 8080 abierto en el Firewall.) else (echo [ERROR] Fallo al abrir puerto 8080)

echo.
echo Limpiando basura de cache...
del /q /f "%BACKEND_DIR%\bootstrap\cache\*.tmp" >nul 2>&1

echo Iniciando tareas ahora mismo...
schtasks /change /tn "SistemaPOS_Reverb" /enable >nul 2>&1
schtasks /change /tn "SistemaPOS_Schedule" /enable >nul 2>&1
schtasks /change /tn "SistemaPOS_Queue" /enable >nul 2>&1
schtasks /run /tn "SistemaPOS_Reverb" >nul 2>&1
timeout /t 3 /nobreak >nul
schtasks /run /tn "SistemaPOS_Schedule" >nul 2>&1
schtasks /run /tn "SistemaPOS_Queue" >nul 2>&1

echo.
echo Procesos PHP corriendo en segundo plano:
tasklist /fi "IMAGENAME eq php-win.exe" /fo table
echo.
echo Listo. Las tareas se iniciaran de forma 100% invisible en cada inicio de sesion.
exit /b !EXIT_CODE!
