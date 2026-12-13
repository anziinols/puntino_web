<?php
$u=$argv[1];
$ch=curl_init($u);curl_setopt_array($ch,[CURLOPT_RETURNTRANSFER=>1,CURLOPT_FOLLOWLOCATION=>1,CURLOPT_ENCODING=>'',CURLOPT_USERAGENT=>'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36',CURLOPT_HTTPHEADER=>['Accept-Language: en-AU,en;q=0.9','Referer: https://www.racingandsports.com.au/']]);
$b=curl_exec($ch);echo "HTTP ",curl_getinfo($ch,CURLINFO_HTTP_CODE)," ",curl_getinfo($ch,CURLINFO_CONTENT_TYPE)," len=",strlen($b),"\n";
file_put_contents($argv[2],$b);
