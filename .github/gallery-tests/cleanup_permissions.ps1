# Deny access only inside this job's disposable directory. Use real Windows
# permissions even when the runner is a member of Administrators.
$ErrorActionPreference = 'Stop'
$root = New-Item -Path (Join-Path $env:RUNNER_TEMP ([guid]::NewGuid().ToString())) -ItemType Directory
try {
    $folder = New-Item -Path (Join-Path $root.FullName 'source') -ItemType Directory
    $source = Join-Path $folder.FullName 'photo.jpg'
    $target = Join-Path $root.FullName 'import.jpg'
    [IO.File]::WriteAllText($source, 'photo')
    $identity = [Security.Principal.WindowsIdentity]::GetCurrent().User
    $original = Get-Acl -LiteralPath $source
    $parent = Get-Acl -LiteralPath $folder.FullName

    function Set-CleanupDenial($path, $rights) {
        $acl = Get-Acl -LiteralPath $path
        $acl.AddAccessRule([Security.AccessControl.FileSystemAccessRule]::new($identity, $rights, 'Deny'))
        Set-Acl -LiteralPath $path -AclObject $acl
    }

    function Test-CleanupMove($mode) {
        php "$PSScriptRoot/cleanup_permissions.php" $source $target $mode
        if ($LASTEXITCODE -ne 0) { throw "Cleanup permission test failed for $mode" }
    }

    try {
        Set-CleanupDenial $source 'ReadData'
        Test-CleanupMove 'read'
        Set-Acl -LiteralPath $source -AclObject $original
        $photo = Join-Path $folder.FullName 'edit.png'
        php -r '$photo = imagecreatetruecolor(60,40); if (!imagepng($photo, $argv[1])) exit(1);' $photo
        if ($LASTEXITCODE -ne 0) { throw 'Could not create an image for the rotation test' }
        Set-CleanupDenial $source 'Delete'
        Set-CleanupDenial $folder.FullName 'DeleteSubdirectoriesAndFiles,CreateFiles'
        Test-CleanupMove 'remove'
        php "$PSScriptRoot/rotation_checkpoint.php" denied $photo
        if ($LASTEXITCODE -ne 0) { throw 'Editing a photo in a protected directory failed the NTFS test' }
    }
    finally {
        Set-Acl -LiteralPath $folder.FullName -AclObject $parent
        Set-Acl -LiteralPath $source -AclObject $original
    }
    Test-CleanupMove 'retry'
}
finally {
    Remove-Item -LiteralPath $root.FullName -Recurse -Force
}
if (Test-Path -LiteralPath $root.FullName) { throw 'Cleanup left its NTFS fixture behind' }
