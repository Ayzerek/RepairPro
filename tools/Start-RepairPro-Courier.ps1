[CmdletBinding()]
param(
    [string]$LanIp,
    [string]$XamppRoot = 'C:\xamppWindows',
    [ValidateSet(8444)][int]$Port = 8444,
    [switch]$Restart
)
$ErrorActionPreference = 'Stop'
$state = Join-Path $env:LOCALAPPDATA 'RepairPro\courier-gateway'
$existingCa = Join-Path $env:LOCALAPPDATA 'RepairPro\mobile-api'
$apache = Join-Path $XamppRoot 'apache'
$httpd = Join-Path $apache 'bin\httpd.exe'
$openssl = Join-Path $apache 'bin\openssl.exe'
foreach ($file in @($httpd, $openssl)) {
    if (!(Test-Path -LiteralPath $file -PathType Leaf)) { throw "Missing prerequisite: $file" }
}

function Write-Utf8([string]$Path, [string]$Value) {
    [IO.File]::WriteAllText($Path, $Value, (New-Object Text.UTF8Encoding($false)))
}
function Run-OpenSSL([string[]]$ArgList) {
    & $openssl @ArgList | Out-Null
    if ($LASTEXITCODE -ne 0) { throw 'OpenSSL failed. Review the preceding diagnostic.' }
}
function Apache-Path([string]$Path) {
    if ($Path.Contains('"')) { throw 'Invalid quotation mark in Apache path.' }
    return $Path.Replace('\','/')
}

[IO.Directory]::CreateDirectory($state) | Out-Null
$sid = [Security.Principal.WindowsIdentity]::GetCurrent().User.Value
& icacls.exe $state /inheritance:r /grant:r "*${sid}:(OI)(CI)F" '*S-1-5-18:(OI)(CI)F' | Out-Null
if ($LASTEXITCODE -ne 0) { throw 'Could not protect the local certificate and configuration directory.' }
$empty = Join-Path $state 'empty-root'
[IO.Directory]::CreateDirectory($empty) | Out-Null
$previous = Join-Path $state 'listener-ip.txt'
if (!$LanIp -and (Test-Path -LiteralPath $previous)) {
    $last = [IO.File]::ReadAllText($previous).Trim()
    if (Get-NetIPAddress -AddressFamily IPv4 -IPAddress $last -ErrorAction SilentlyContinue) { $LanIp = $last }
}
if (!$LanIp) {
    $adapter = Get-NetIPConfiguration | Where-Object { $_.IPv4DefaultGateway -and $_.NetAdapter.Status -eq 'Up' } | Select-Object -First 1
    if (!$adapter) { throw 'Connect the laptop to the private Wi-Fi network first.' }
    $LanIp = $adapter.IPv4Address[0].IPAddress
}
$binding = Get-NetIPAddress -AddressFamily IPv4 -IPAddress $LanIp -ErrorAction Stop | Select-Object -First 1
$bytes = [Net.IPAddress]::Parse($LanIp).GetAddressBytes()
if (!($bytes[0] -eq 10 -or ($bytes[0] -eq 172 -and $bytes[1] -ge 16 -and $bytes[1] -le 31) -or ($bytes[0] -eq 192 -and $bytes[1] -eq 168))) {
    throw 'An RFC 1918 private LAN IPv4 address is required.'
}
$bits = [int]$binding.PrefixLength
$octets = for ($i=0; $i -lt 4; $i++) {
    $mask = 256 - [math]::Pow(2, 8 - [math]::Max(0, [math]::Min(8, $bits - 8*$i)))
    [int]$bytes[$i] -band [int]$mask
}
$subnet = ($octets -join '.') + "/$bits"
$computer = [Environment]::MachineName
if ($computer -notmatch '^[A-Za-z0-9-]+$') { throw 'Unexpected computer hostname.' }

$caDirectory = if (Test-Path -LiteralPath (Join-Path $existingCa 'ca.pem')) { $existingCa } else { $state }
$ca = Join-Path $caDirectory 'ca.pem'
$caKey = Join-Path $caDirectory 'ca.key'
$cert = Join-Path $state 'server.pem'
$key = Join-Path $state 'server.key'
$der = Join-Path $state 'RepairPro-courier-CA.cer'
$config = Join-Path $state 'courier-gateway.conf'
$env:OPENSSL_CONF = Join-Path $apache 'conf\openssl.cnf'
if ((Test-Path -LiteralPath $ca) -ne (Test-Path -LiteralPath $caKey)) {
    throw 'Incomplete local CA. Restore the original pair before starting.'
}
if (!(Test-Path -LiteralPath $ca)) {
    Run-OpenSSL @('genpkey','-algorithm','EC','-pkeyopt','ec_paramgen_curve:P-256','-out',$caKey)
    Run-OpenSSL @('req','-x509','-new','-sha256','-days','3650','-key',$caKey,'-out',$ca,
        '-subj',"/CN=RepairPro courier CA $computer",'-addext','basicConstraints=critical,CA:TRUE,pathlen:0',
        '-addext','keyUsage=critical,keyCertSign,cRLSign','-addext','subjectKeyIdentifier=hash')
}
& $openssl x509 -in $ca -checkend 2592000 -noout | Out-Null
if ($LASTEXITCODE -ne 0) { throw 'CA expires within 30 days. Renew the local CA before sharing new invitations.' }
$renew = !(Test-Path -LiteralPath $cert) -or !(Test-Path -LiteralPath $key)
if (!$renew) {
    & $openssl verify -CAfile $ca -verify_ip $LanIp $cert | Out-Null
    $renew = $LASTEXITCODE -ne 0
    & $openssl x509 -in $cert -checkend 2592000 -noout | Out-Null
    $renew = $renew -or ($LASTEXITCODE -ne 0)
}
if ($renew) {
    $csr = Join-Path $state 'server.csr'
    $extensionPath = Join-Path $state 'server-extensions.cnf'
    Write-Utf8 $extensionPath @"
[server]
basicConstraints=critical,CA:FALSE
keyUsage=critical,digitalSignature
extendedKeyUsage=serverAuth
subjectAltName=IP:$LanIp,DNS:$computer
subjectKeyIdentifier=hash
authorityKeyIdentifier=keyid,issuer
"@
    Run-OpenSSL @('genpkey','-algorithm','EC','-pkeyopt','ec_paramgen_curve:P-256','-out',$key)
    Run-OpenSSL @('req','-new','-sha256','-key',$key,'-out',$csr,'-subj',"/CN=$computer")
    Run-OpenSSL @('x509','-req','-sha256','-days','365','-in',$csr,'-CA',$ca,'-CAkey',$caKey,
        '-set_serial',('0x' + [guid]::NewGuid().ToString('N')),'-extfile',$extensionPath,'-extensions','server','-out',$cert)
}
Run-OpenSSL @('verify','-CAfile',$ca,'-verify_ip',$LanIp,$cert)
Run-OpenSSL @('x509','-in',$ca,'-outform','DER','-out',$der)
$origin = "https://${LanIp}:$Port"
$url = "$origin/RepairPro/courier_track.php"
$backendRoute = 'http://127.0.0.1:8080/RepairPro/courier_track.php'
$staticRoute = 'http://127.0.0.1:8080$1'
$confText = @"
ServerRoot "$(Apache-Path $apache)"
ServerName ${LanIp}:$Port
Listen ${LanIp}:$Port https
PidFile "$(Apache-Path $state)/httpd.pid"
ErrorLog "$(Apache-Path $state)/gateway-error.log"
LoadModule authz_core_module modules/mod_authz_core.so
LoadModule authz_host_module modules/mod_authz_host.so
LoadModule ssl_module modules/mod_ssl.so
LoadModule proxy_module modules/mod_proxy.so
LoadModule proxy_http_module modules/mod_proxy_http.so
LoadModule headers_module modules/mod_headers.so
LoadModule rewrite_module modules/mod_rewrite.so
ServerTokens Prod
ServerSignature Off
TraceEnable Off
DocumentRoot "$(Apache-Path $empty)"
<Directory "/">
  AllowOverride None
  Require all denied
</Directory>
SSLEngine On
SSLProtocol -all +TLSv1.2 +TLSv1.3
SSLCertificateFile "$(Apache-Path $cert)"
SSLCertificateKeyFile "$(Apache-Path $key)"
ProxyRequests Off
ProxyTimeout 20
ProxyAddHeaders Off
RewriteEngine On
RewriteCond %{QUERY_STRING} ^t=([0-9a-f]{64})$
RewriteRule ^/RepairPro/courier_track\.php$ - [E=RP_COURIER_TOKEN:%1]
RewriteCond %{ENV:RP_COURIER_TOKEN} !^$
RewriteRule ^/RepairPro/courier_track\.php$ "$backendRoute" [P,QSD,L]
RewriteCond %{QUERY_STRING} ^(?:j=[0-9a-f]{20}(?:&doc=(?:route|handoff))?)?$
RewriteRule ^/RepairPro/courier_track\.php$ "$backendRoute" [P,L]
RewriteCond %{QUERY_STRING} ^$
RewriteRule "^(/RepairPro/desktop_assets/(?:theme\.css|courier\.css|courier\.js))$" "$staticRoute" [P,L]
RewriteRule ^ - [F,L]
<Location "/">
  Require all denied
</Location>
<LocationMatch "^/RepairPro/(?:courier_track\.php|desktop_assets/(?:theme\.css|courier\.css|courier\.js))$">
  <RequireAll>
    Require ip $subnet
    Require method GET POST
  </RequireAll>
  RequestHeader unset X-RepairPro-Courier-Token
  RequestHeader set X-RepairPro-Courier-Token "%{RP_COURIER_TOKEN}e" env=RP_COURIER_TOKEN
  RequestHeader set X-Forwarded-Proto "https"
  Header always set Referrer-Policy "no-referrer"
</LocationMatch>
"@
$configChanged = !(Test-Path -LiteralPath $config) -or ([IO.File]::ReadAllText($config) -ne $confText)
Write-Utf8 $config $confText
& $httpd -t -f $config
if ($LASTEXITCODE -ne 0) { throw 'Dedicated Apache configuration failed validation.' }

$processes = @(Get-CimInstance Win32_Process -Filter "Name='httpd.exe'")
$own = @($processes | Where-Object {
    $_.ExecutablePath -eq $httpd -and $_.CommandLine -and
    $_.CommandLine.Replace('/','\').IndexOf($config,[StringComparison]::OrdinalIgnoreCase) -ge 0
})
if ($own.Count -and ($Restart -or $renew -or $configChanged)) {
    $ids = @($own | ForEach-Object ProcessId)
    $children = @($processes | Where-Object { $_.ExecutablePath -eq $httpd -and $_.ParentProcessId -in $ids })
    $all = @($own + $children | Sort-Object ProcessId -Unique)
    foreach ($p in $all) { Stop-Process -Id $p.ProcessId -ErrorAction SilentlyContinue }
    foreach ($p in $all) { Wait-Process -Id $p.ProcessId -Timeout 10 -ErrorAction SilentlyContinue }
    $own = @()
}
if (!$own.Count) {
    if (Get-NetTCPConnection -State Listen -LocalPort $Port -ErrorAction SilentlyContinue) {
        throw "Port $Port is already in use. No other service was stopped."
    }
    $worker = Start-Process -FilePath $httpd -ArgumentList @('-f', ('"' + $config + '"')) -WorkingDirectory $state -WindowStyle Hidden -PassThru
    for ($i=0; $i -lt 30; $i++) {
        if ($worker.HasExited) { throw "Dedicated Apache exited. See $state\gateway-error.log" }
        if (Get-NetTCPConnection -State Listen -LocalAddress $LanIp -LocalPort $Port -ErrorAction SilentlyContinue) { break }
        Start-Sleep -Milliseconds 200
    }
}
if (!(Get-NetTCPConnection -State Listen -LocalAddress $LanIp -LocalPort $Port -ErrorAction SilentlyContinue)) { throw 'The TLS listener did not start.' }
Write-Utf8 $previous $LanIp
Write-Utf8 (Join-Path $XamppRoot "repairpro-courier-origin.txt") $origin
Write-Output $url
