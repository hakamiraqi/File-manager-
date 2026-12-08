; Masmari offline server: one Setup.exe around the offline folder (built by offline-windows.yml).
; Compile: ISCC.exe /DSrc=C:\FileNestOffline /DBuildNo=123 /O<out> Masmari.iss
; Installs into C:\Masmari (the panel keeps its data next to FileNest.exe, so the folder must be
; writable: Program Files is not), adds Start menu and desktop shortcuts and the firewall rules
; the panel's «السماح لأجهزة الشبكة» button would add. Reinstalling over it keeps the data and config.txt.

#ifndef Src
  #define Src "C:\FileNestOffline"
#endif
#ifndef BuildNo
  #define BuildNo "0"
#endif

[Setup]
AppId={{6F2B8A41-5C3E-4D7A-9B1F-4A8E2C9D7B35}
AppName=Masmari Offline Server
AppVerName=Masmari Offline Server (build {#BuildNo})
AppVersion=1.0.{#BuildNo}
AppPublisher=Masmari
DefaultDirName=C:\Masmari
DisableProgramGroupPage=yes
UsePreviousAppDir=yes
PrivilegesRequired=admin
ArchitecturesAllowed=x64compatible
ArchitecturesInstallIn64BitMode=x64compatible
MinVersion=10.0
Compression=lzma2/max
SolidCompression=yes
LZMAUseSeparateProcess=yes
OutputBaseFilename=Masmari-Offline-Setup
SetupIconFile=..\panel\icon.ico
UninstallDisplayIcon={app}\FileNest.exe
WizardStyle=modern
CloseApplications=no

[Languages]
Name: "ar"; MessagesFile: "compiler:Languages\Arabic.isl"
Name: "en"; MessagesFile: "compiler:Default.isl"

[Tasks]
Name: "desktopicon"; Description: "{cm:CreateDesktopIcon}"; GroupDescription: "{cm:AdditionalIcons}"

[Dirs]
Name: "{app}"; Permissions: users-modify

[Files]
Source: "{#Src}\*"; DestDir: "{app}"; Excludes: "config.txt"; Flags: ignoreversion recursesubdirs createallsubdirs
Source: "{#Src}\config.txt"; DestDir: "{app}"; Flags: onlyifdoesntexist uninsneveruninstall

[Icons]
Name: "{autoprograms}\Masmari"; Filename: "{app}\FileNest.exe"; WorkingDir: "{app}"
Name: "{autodesktop}\Masmari"; Filename: "{app}\FileNest.exe"; WorkingDir: "{app}"; Tasks: desktopicon

[Run]
Filename: "{sys}\netsh.exe"; Parameters: "advfirewall firewall delete rule name=""FileNest Web"""; Flags: runhidden; StatusMsg: "Firewall..."
Filename: "{sys}\netsh.exe"; Parameters: "advfirewall firewall delete rule name=""FileNest DNS"""; Flags: runhidden
Filename: "{sys}\netsh.exe"; Parameters: "advfirewall firewall add rule name=""FileNest Web"" dir=in action=allow protocol=TCP localport=80,443 remoteip=localsubnet profile=any"; Flags: runhidden
Filename: "{sys}\netsh.exe"; Parameters: "advfirewall firewall add rule name=""FileNest DNS"" dir=in action=allow protocol=UDP localport=53 remoteip=localsubnet profile=any"; Flags: runhidden
Filename: "{app}\FileNest.exe"; WorkingDir: "{app}"; Description: "{cm:LaunchProgram,Masmari}"; Flags: nowait postinstall skipifsilent runasoriginaluser

[UninstallRun]
Filename: "{app}\FileNest.exe"; Parameters: "--stop"; WorkingDir: "{app}"; Flags: runhidden waituntilterminated; RunOnceId: "StopServer"
Filename: "{sys}\netsh.exe"; Parameters: "advfirewall firewall delete rule name=""FileNest Web"""; Flags: runhidden; RunOnceId: "FwWeb"
Filename: "{sys}\netsh.exe"; Parameters: "advfirewall firewall delete rule name=""FileNest DNS"""; Flags: runhidden; RunOnceId: "FwDns"

[Code]
// Stop a running server before files are replaced (reinstall or update over an older copy).
function PrepareToInstall(var NeedsRestart: Boolean): String;
var
  Code: Integer;
  Exe: String;
begin
  Result := '';
  Exe := ExpandConstant('{app}\FileNest.exe');
  if FileExists(Exe) then
    Exec(Exe, '--stop', ExpandConstant('{app}'), SW_HIDE, ewWaitUntilTerminated, Code);
end;
