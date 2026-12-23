<?php
namespace PsychAssessments\Tests\Intimacy;

/**
 * Isolated draft engine. Not registered with WordPress.
 * Source: Persian edition, pp. 48, 54, 58–61.
 * Unverified ratios and missing physical C remain null.
 */
final class DraftEngine {
    const MAP = [
        'emotional'=>[1,2,3,4,5], 'psychological'=>[6,7,8,9,10],
        'intellectual'=>[11,12,13,14,15], 'sexual'=>[16,17,18,19,20],
        'spiritual'=>[25,26,27,28,29], 'aesthetic'=>[30,31,32,33,34],
        'social'=>[35,36,37,38,39], 'physical'=>[21,22,null,23,24],
    ];
    private static function integer($v, int $min, int $max): ?int {
        if (!is_int($v) && !(is_string($v) && preg_match('/^[0-9]+$/D',$v))) return null;
        $n=(int)$v;
        return $n >= $min && $n <= $max ? $n : null;
    }
    private static function duration($v): ?int {
        if (!is_array($v)) return null;
        $h=self::integer($v['hours']??null,0,24);
        $m=self::integer($v['minutes']??null,0,59);
        if ($h===null || $m===null || $h*60+$m>1440) return null;
        return $h*60+$m;
    }
    private static function total(array $rows,string $key): ?int {
        $sum=0;
        foreach ($rows as $row) {
            if ($row[$key]===null) return null;
            $sum+=$row[$key];
        }
        return $sum;
    }
    public static function calculate(array $answers): array {
        $rows=[]; $missing=[];
        for ($i=1;$i<=39;$i++) {
            if (self::integer($answers[$i]??null,1,10)===null) $missing[]=$i;
        }
        foreach(self::MAP as $id=>$ids) {
            $v=array_map(static function($q) use ($answers) {
                return $q===null ? null : self::integer($answers[$q]??null,1,10);
            },$ids);
            [$a,$b,$c,$d,$e]=$v;
            $rows[$id]=[
                'need'=> $a!==null && $b!==null ? $a*$b : null,
                'raw_satisfaction'=> $c!==null && $b!==null ? $c*$b : null,
                'receptivity'=>null,'reciprocity'=>null,
            ];
        }
        $sat=$answers[40]??null;
        $time=['satisfied'=>is_bool($sat)?$sat:null,
            'minimum_minutes'=>self::duration($answers[41]??null),
            'desired_minutes'=>self::duration($answers[42]??null)];
        foreach(array_values($time) as $i=>$v) if ($v===null) $missing[]=40+$i;
        return ['status'=>'draft_not_for_clinical_use','total'=>null,
            'domains'=>$rows,'totals'=>['need'=>self::total($rows,'need'),
            'receptivity'=>null,'reciprocity'=>null],
            'time'=>$time,'invalid_or_missing'=>$missing];
    }
    public static function individual(array $answers): array {
        $r=self::calculate($answers);
        $needs=array_filter(array_column($r['domains'],'need',null),static function($v){return $v!==null;});
        $r['highest_need_domains']=[];
        if ($r['totals']['need']!==null && $needs) {
            $max=max($needs);
            foreach($r['domains'] as $id=>$row) if($row['need']===$max) $r['highest_need_domains'][]=$id;
        }
        $r['interpretation_fa']='شدت نیاز بیانگر اهمیت گزارش‌شده است، نه اختلال. رضایت از پذیرندگی و تقابل تا تأیید فرمول‌ها قابل تفسیر نیست.';
        return $r;
    }
    // Caller must independently authorize clinician and verify explicit couple linkage.
    public static function compare(array $first,array $second): array {
        $a=self::individual($first); $b=self::individual($second);
        $charts=[];
        foreach(['need','receptivity','reciprocity'] as $key) {
            $charts[$key]=[];
            foreach(self::MAP as $id=>$unused) {
                $x=$a['domains'][$id][$key]; $y=$b['domains'][$id][$key];
                $charts[$key][]=['domain'=>$id,'first'=>$x,'second'=>$y,
                    'difference'=>$x!==null && $y!==null ? $x-$y : null];
            }
        }
        $charts['time']=[];
        foreach(['minimum_minutes','desired_minutes'] as $key) {
            $x=$a['time'][$key]; $y=$b['time'][$key];
            $charts['time'][]=['measure'=>$key,'first'=>$x,'second'=>$y,
                'difference'=>$x!==null && $y!==null ? $x-$y : null];
        }
        return ['status'=>'draft_not_for_clinical_use','charts'=>$charts,
            'time_satisfaction'=>[$a['time']['satisfied'],$b['time']['satisfied']],
            'totals'=>[$a['totals'],$b['totals']],
            'interpretation_fa'=>'اختلاف نمره‌ها توصیفی است و به معنای ناسازگاری یا مقصر بودن یکی از همسران نیست.'];
    }
}
