[CmdletBinding(DefaultParameterSetName='Id')]
param(
    [Parameter(Mandatory,ParameterSetName='Id')][ValidateRange(1,2147483647)][int]$UserId,
    [Parameter(Mandatory,ParameterSetName='Email')][Parameter(Mandatory,ParameterSetName='New')][string]$Email,
    [Parameter(Mandatory,ParameterSetName='New')][switch]$Create,
    [Parameter(Mandatory,ParameterSetName='New')][string]$Name,
    [Parameter(ParameterSetName='New')][string]$Phone,
    [switch]$Master,
    [switch]$KeepClientPassword,
    [ValidateRange(1,2147483647)][int]$ReplaceOwnerId,
    [string]$Php
)
$ErrorActionPreference = 'Stop'
$program = Join-Path $PSScriptRoot 'provision-owner.php'
if (!$Php) {
    $xamppPhp = Join-Path (Split-Path (Split-Path (Split-Path $PSScriptRoot))) 'php/php.exe'
    if (Test-Path -LiteralPath $xamppPhp) { $Php = $xamppPhp }
    else { $Php = (Get-Command php -ErrorAction Stop).Source }
}
if ($Master -and $ReplaceOwnerId) { throw 'A transfer can designate only a proprietor.' }
$arguments = @($program)
if ($PSCmdlet.ParameterSetName -eq 'Id') { $arguments += "--user-id=$UserId" } else { $arguments += "--email=$Email" }
if ($Create) { $arguments += @('--create', "--name=$Name"); if ($Phone) { $arguments += "--phone=$Phone" } }
if ($Master) { $arguments += '--master' }
if ($ReplaceOwnerId) { $arguments += "--replace-owner-id=$ReplaceOwnerId" }
if ($KeepClientPassword) {
    if ($Master -or $Create -or $ReplaceOwnerId) { throw 'Keeping the password requires a first owner selected from existing client accounts.' }
    $arguments += '--keep-client-password'
    & $Php @arguments
    if ($LASTEXITCODE -ne 0) { throw 'The account was not provisioned.' }
    return
}
$arguments += '--password-stdin'
$secret = Read-Host 'New password for this account (12 characters minimum)' -AsSecureString
$confirmation = Read-Host 'Repeat the new password' -AsSecureString
$a=[IntPtr]::Zero
$b=[IntPtr]::Zero
try {
    $a=[Runtime.InteropServices.Marshal]::SecureStringToBSTR($secret)
    $b=[Runtime.InteropServices.Marshal]::SecureStringToBSTR($confirmation)
    $plain=[Runtime.InteropServices.Marshal]::PtrToStringBSTR($a)
    if (![string]::Equals($plain,[Runtime.InteropServices.Marshal]::PtrToStringBSTR($b),[StringComparison]::Ordinal)) {
        throw 'Passwords do not match.'
    }
    $OutputEncoding=New-Object Text.UTF8Encoding($false)
    $plain | & $Php @arguments
    if ($LASTEXITCODE -ne 0) { throw 'The account was not provisioned.' }
} finally {
    if ($a -ne [IntPtr]::Zero) { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($a) }
    if ($b -ne [IntPtr]::Zero) { [Runtime.InteropServices.Marshal]::ZeroFreeBSTR($b) }
    $plain=$null
    $secret.Dispose()
    $confirmation.Dispose()
}
