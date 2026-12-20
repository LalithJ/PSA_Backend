@echo off
setlocal enabledelayedexpansion

set "SRC_ROOT=M:\Projects\Laravel\PSA\PSA_Updated_Version\psb"
set "DEST_ROOT=%USERPROFILE%\Desktop\laravel_python_boundary_DEBUG"

echo ============================================================
echo FLAT COPY: Laravel ^{-^>^} Python provider-service boundary
echo Source: %SRC_ROOT%
echo Dest  : %DEST_ROOT%
echo ============================================================

if not exist "%SRC_ROOT%" (
    echo ERROR: Source path does not exist: %SRC_ROOT%
    pause
    exit /b 1
)
if not exist "%DEST_ROOT%" mkdir "%DEST_ROOT%"

set /a COUNT=0
set /a DUPS=0
set /a MISSING=0

rem ------------------------------------------------------------------
rem 1. FILES WITH EXACT RELATIVE PATHS (verified against your list)
rem ------------------------------------------------------------------
for %%F in (
    "app\Services\SearchJobs\SearchJobRunner.php"
    "app\Services\SearchJobs\PythonProviderServiceClient.php"
    "app\Services\SearchJobs\ProviderJobNotFoundException.php"
    "app\Services\SearchJobs\SearchJobService.php"
    "app\Services\SearchJobs\OurScraperProvider.php"
    "app\Services\SearchJobs\SearchProviderContract.php"
    "app\Http\Controllers\Api\SearchJobController.php"
    "app\Http\Controllers\Api\PeopleController.php"
    "app\Services\PromotedDataImporter.php"
    "app\Console\Commands\RunSearchJobs.php"
    "app\Models\SearchJob.php"
    "app\Models\SearchProviderAttempt.php"
    "app\Models\SearchJobSubscriber.php"
    "app\Models\SearchHistory.php"
    "app\Models\Person.php"
    "app\Providers\AppServiceProvider.php"
    "config\searchjobs.php"
    ".env.example"
) do (
    set "REL=%%~F"
    set "NAME=%%~nxF"
    if exist "%SRC_ROOT%\!REL!" (
        set "TARGET=%DEST_ROOT%\!NAME!"
        if exist "!TARGET!" (
            for %%P in ("%SRC_ROOT%\!REL!") do set "PARENT=%%~nxP"
            set "TARGET=%DEST_ROOT%\!PARENT!_!NAME!"
            set /a DUPS+=1
        )
        copy /y "%SRC_ROOT%\!REL!" "!TARGET!" >nul
        if not errorlevel 1 (
            set /a COUNT+=1
            echo   + !REL!
        ) else (
            echo   FAILED: !REL!
        )
    ) else (
        set /a MISSING+=1
        echo   MISSING: !REL!
    )
)

rem ------------------------------------------------------------------
rem 2. MIGRATIONS (search_jobs / search_provider_attempts) — by pattern
rem ------------------------------------------------------------------
echo.
echo Scanning migrations for search_jobs / search_provider_attempts ...
for /r "%SRC_ROOT%\database\migrations" %%F in (*.php) do (
    set "FN=%%~nxF"
    echo !FN! | findstr /i /c:"search_jobs" /c:"search_provider_attempts" /c:"search_job" /c:"provider_attempt" >nul
    if not errorlevel 1 (
        set "TARGET=%DEST_ROOT%\!FN!"
        if exist "!TARGET!" (
            for %%P in ("%%F\..") do set "PARENT=%%~nxP"
            set "TARGET=%DEST_ROOT%\!PARENT!_!FN!"
            set /a DUPS+=1
        )
        copy /y "%%F" "!TARGET!" >nul
        if not errorlevel 1 (
            set /a COUNT+=1
            echo   + !FN!
        ) else (
            echo   FAILED: !FN!
        )
    )
)

echo.
echo ------------------------------------------------------------
echo Copied  : !COUNT! file^(s^)
echo Missing : !MISSING! file^(s^)
echo Renamed : !DUPS! collision^(s^)
echo Dest    : %DEST_ROOT%
echo ------------------------------------------------------------
pause