<?php
declare(strict_types=1);
namespace App;

/** An account-controlled relay must never be able to reach internal services. */
final class ApiEndpoint
{
    public static function normalize(string $value): string
    {
        $value=trim($value);
        if ($value==='' || strlen($value)>2048 || preg_match('/[\x00-\x20\x7f\\\\]/',$value)) throw new ApiException('API 线路格式不正确。',422);
        $parts=parse_url($value);
        if (!is_array($parts) || strtolower((string)($parts['scheme']??''))!=='https'
            || !isset($parts['host']) || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])) {
            throw new ApiException('API 线路必须是 HTTPS 地址，且不能包含账号、密码、查询参数或片段。',422);
        }
        $host=strtolower((string)$parts['host']);
        $ipHost=str_starts_with($host,'[')&&str_ends_with($host,']')?substr($host,1,-1):$host;
        $isIp=filter_var($ipHost,FILTER_VALIDATE_IP)!==false;
        if ($isIp && !self::publicIp($ipHost)) throw new ApiException('API 线路不能指向本机或内部网络。',422);
        if (!$isIp) {
            $host=rtrim($host,'.');
            if (strlen($host)>253 || !preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z](?:[a-z0-9-]{0,61}[a-z0-9])?$/D',$host)) {
                throw new ApiException('API 线路域名无效。',422);
            }
        }
        $port=$parts['port']??null;
        if ($port!==null && ($port<1 || $port>65535)) throw new ApiException('API 线路端口无效。',422);
        $path=rtrim((string)($parts['path']??''),'/');
        if ($path==='') $path='/v1';
        return 'https://'.$host.($port!==null?':'.$port:'').$path;
    }

    private static function prefix(string $ip,string $network,int $bits): bool
    {
        $address=inet_pton($ip);$base=inet_pton($network);
        if ($address===false || $base===false || strlen($address)!==strlen($base)) return false;
        $bytes=intdiv($bits,8);$remaining=$bits%8;
        if (substr($address,0,$bytes)!==substr($base,0,$bytes)) return false;
        if ($remaining===0) return true;
        $mask=(0xff << (8-$remaining)) & 0xff;
        return (ord($address[$bytes]) & $mask)===(ord($base[$bytes]) & $mask);
    }

    public static function publicIp(string $ip): bool
    {
        if (filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV4)) {
            foreach ([
                ['0.0.0.0',8],['10.0.0.0',8],['100.64.0.0',10],['127.0.0.0',8],
                ['169.254.0.0',16],['172.16.0.0',12],['192.0.0.0',24],['192.0.2.0',24],
                ['192.88.99.0',24],['192.168.0.0',16],['198.18.0.0',15],['198.51.100.0',24],
                ['203.0.113.0',24],['224.0.0.0',4],['240.0.0.0',4],
            ] as [$network,$bits]) if (self::prefix($ip,$network,$bits)) return false;
            return true;
        }
        if (filter_var($ip,FILTER_VALIDATE_IP,FILTER_FLAG_IPV6)) {
            return self::prefix($ip,'2000::',3)
                && !self::prefix($ip,'2001::',23)
                && !self::prefix($ip,'2001:db8::',32)
                && !self::prefix($ip,'2002::',16);
        }
        return false;
    }

    /** Resolve once, validate every answer, then pin the address in cURL. */
    public static function resolve(string $value, ?callable $resolver=null): array
    {
        $base=self::normalize($value);$parts=parse_url($base);
        $host=(string)$parts['host'];$ipHost=str_starts_with($host,'[')?substr($host,1,-1):$host;
        if (filter_var($ipHost,FILTER_VALIDATE_IP)!==false) return ['base'=>$base,'resolve'=>[]];
        if ($resolver!==null) {
            $addresses=$resolver($host);
        } else {
            $records=@dns_get_record($host,DNS_A|DNS_AAAA);$addresses=[];
            if (is_array($records)) foreach ($records as $record) {
                if (isset($record['ip'])) $addresses[]=$record['ip'];
                if (isset($record['ipv6'])) $addresses[]=$record['ipv6'];
            }
            if (!$addresses) $addresses=@gethostbynamel($host)?:[];
        }
        if (!is_array($addresses) || !$addresses) throw new ApiException('无法解析 API 线路域名。',502);
        foreach ($addresses as $ip) if (!is_string($ip) || !self::publicIp($ip)) throw new ApiException('API 线路解析到了内部或保留网络地址。',422);
        $addresses=array_values(array_unique($addresses));
        usort($addresses,static fn($a,$b)=>(str_contains($a,':')?1:0)<=>(str_contains($b,':')?1:0));
        $selected=$addresses[0];$selected=str_contains($selected,':')?'['.$selected.']':$selected;
        return ['base'=>$base,'resolve'=>[$host.':'.($parts['port']??443).':'.$selected]];
    }
}
