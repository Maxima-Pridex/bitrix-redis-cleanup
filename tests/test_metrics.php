<?php
declare(strict_types=1);

// Standalone mock Redis tests for development, no server connection or deletions.
if (!extension_loaded('redis')) {
    class Redis {
        public array $sections=[];
        public function info(string $section): array {
            if ($section==='memory' && isset($this->sections['throw'])) throw new RuntimeException('test');
            return $this->sections[$section]??[];
        }
    }
}
require_once dirname(__DIR__).'/bitrix_redis_cleanup.php';
if (extension_loaded('redis')) {
    echo "Mock Redis tests skipped (native extension is loaded); local self-test still applies.\n";
    exit(0);
}
$r=new Redis();
$r->sections=['keyspace'=>['db0'=>'keys=3637767,expires=73092,avg_ttl=12345'], 'memory'=>['used_memory'=>1431647936, 'lazyfree_pending_objects'=>0]];
$line=autoMetrics($r,0);
foreach (['redis_keys=3637767','redis_expires=73092','redis_memory=1431647936','lazyfree_pending=0'] as $field)
    insist(str_contains($line,$field),'Missing metric '.$field);
$r->sections=['keyspace'=>['db1'=>['keys'=>14,'expires'=>2]],'memory'=>[]];
$line=autoMetrics($r,1);
insist(str_contains($line,'redis_keys=14') && str_contains($line,'redis_expires=2'),'Array-form Redis keyspace');
$r->sections=['keyspace'=>[], 'throw'=>true];
$line=autoMetrics($r,0);
insist(str_contains($line,'redis_keys=0') && str_contains($line,'redis_memory=N/A'),'No-DB/error Redis metrics');
$values=systemMetrics("MemTotal: 2048 kB\nMemAvailable: 1024 kB\nSwapTotal: 0 kB\nSwapFree: 0 kB\n", "pswpin 0\npswpout 0\n", []);
insist($values['swap_used']===0 && $values['zram_enabled']===0 && $values['ram_total']===2097152,'Absent SWAP/ZRAM');
echo "Metrics tests OK (Redis INFO variants, missing data, absent SWAP/ZRAM).\n";
