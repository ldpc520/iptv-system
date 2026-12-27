<?php
// proxy-scripts/ 目录守卫：直接访问本目录一律 403。
// 放在这里的代理脚本只能经 IPTV 系统签名播放地址在服务端执行，不对外直接开放。
http_response_code(403);
header('Content-Type: text/plain; charset=utf-8');
exit("403 Forbidden\n");
