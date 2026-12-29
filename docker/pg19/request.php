<?php
$key='audit'.bin2hex(random_bytes(12));
function requestProbe($id,$action,$cookies=[]){
 global $key;
 $ch=curl_init("http://127.0.0.1:19104/$key/$action");
 curl_setopt_array($ch,[CURLOPT_HTTPHEADER=>["Host: $id.sab19.localhost","Accept: application/json","Cookie: ".implode('; ',$cookies)],CURLOPT_HEADER=>true,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>15]);
 $s=curl_exec($ch);
 $code=curl_getinfo($ch,CURLINFO_HTTP_CODE);
 $body=substr($s,curl_getinfo($ch,CURLINFO_HEADER_SIZE));
 echo "$id HTTP $code\n";
 if($id==='unknown') {if($code!==404)exit(2);return;}
 if($code!==200||$body!=='sab19_'.$id)exit(1);
 if(!preg_match('/Set-Cookie: (sab19_dev_session_[^=]+)=([^;]+)/i',$s,$m))exit(3);
 return [$m[1],$m[2]];
}
$ids=json_decode(getenv('SAB_PROBE_IDS'),true,512,JSON_THROW_ON_ERROR);
[$a,$av]=requestProbe('a','new');
[$b,$bv]=requestProbe('b','new',["$a=$av","sab19_dev_session_site_".$ids["b"]."=$av"]);
if($a!=="sab19_dev_session_site_".$ids["a"] || $b!=="sab19_dev_session_site_".$ids["b"])exit(4);
requestProbe('unknown','read',["$a=$av"]);
requestProbe('a','read',["$a=$av","$b=$bv"]);
requestProbe('b','read',["$b=$bv"]);
