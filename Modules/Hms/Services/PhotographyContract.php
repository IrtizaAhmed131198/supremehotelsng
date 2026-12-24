<?php
namespace Modules\Hms\Services;
class PhotographyContract
{
    public static function snapshot($b): array {return $b->operational_snapshot ?: $b->snapshot;}
    /** Exact floor(a*b/d), with bounded integer intermediates for currency allocation. */
    public static function ratio(int $a,int $b,int $d): int
    {
        if($d<=0 || $a<0 || $b<0 || $b>$d)throw new \InvalidArgumentException('Invalid allocation.');
        $q=0;$r=0;$part=intdiv($a,$d);$rem=$a%$d;
        while($b>0){
            if($b%2){$q+=$part;$r+=$rem;if($r>=$d){$r-=$d;$q++;}}
            $b=intdiv($b,2);if(!$b)break;$part*=2;$rem*=2;if($rem>=$d){$rem-=$d;$part++;}
        }
        return $q;
    }
}
