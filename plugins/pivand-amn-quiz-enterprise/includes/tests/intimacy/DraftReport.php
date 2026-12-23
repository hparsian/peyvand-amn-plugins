<?php
namespace PsychAssessments\Tests\Intimacy;

/** Static, print-friendly draft report. No scripts or external dependencies. */
final class DraftReport {
    const LABELS=['emotional'=>'عاطفی','psychological'=>'روان‌شناختی','intellectual'=>'عقلانی','sexual'=>'جنسی','spiritual'=>'معنوی','aesthetic'=>'زیباشناختی','social'=>'اجتماعی ـ تفریحی','physical'=>'جسمی','minimum_minutes'=>'حداقل زمان','desired_minutes'=>'زمان دلخواه'];
    private static function esc($v): string {return htmlspecialchars((string)$v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
    private static function panel(string $title,array $rows,int $max,string $unit): string {
        $h='<section style="margin:16px 0"><h3>'.self::esc($title).'</h3><table style="width:100%;border-collapse:collapse"><thead><tr><th>حوزه</th><th>همسر اول</th><th>همسر دوم</th><th>اختلاف (اول منهای دوم)</th></tr></thead><tbody>';
        foreach($rows as $row){
            $key=$row['domain']??$row['measure'];
            $h.='<tr><th scope="row">'.self::esc(self::LABELS[$key]??$key).'</th>';
            foreach(['first','second'] as $side){
                $v=$row[$side];
                $h.='<td>';
                if($v===null){$h.='نامشخص';}
                else {
                    $width=max(0,min(100,100*$v/$max));
                    $color=$side==='first'?'#2563eb':'#0f766e';
                    $h.=self::esc($v).' '.self::esc($unit).'<div style="background:#eee;height:10px"><div style="height:10px;background:'.$color.';width:'.$width.'%"></div></div>';
                }
                $h.='</td>';
            }
            $h.='<td>'.self::esc($row['difference']??'نامشخص').'</td></tr>';
        }
        return $h.'</tbody></table></section>';
    }
    public static function renderComparison(array $a,array $b): string {
        $r=DraftEngine::compare($a,$b);
        $h='<article dir="rtl" lang="fa"><h2>پیش‌نمایش آزمایشی مقایسه نیازهای صمیمیت</h2><p>غیرقابل استفاده بالینی؛ فرمول‌های رضایت هنوز تأیید نشده‌اند.</p>';
        foreach(['need'=>'شدت نیاز','receptivity'=>'رضایت از پذیرندگی','reciprocity'=>'رضایت از تقابل','time'=>'صمیمیت زمانی'] as $key=>$title){
            $h.=self::panel($title,$r['charts'][$key],$key==='time'?1440:100,$key==='time'?'دقیقه':'');
        }
        $h.='<p>رضایت زمانی: ';
        foreach($r['time_satisfaction'] as $i=>$v) $h.='همسر '.($i+1).': '.($v===null?'نامشخص':($v?'بله':'خیر')).' ؛ ';
        return $h.'</p><p>'.self::esc($r['interpretation_fa']).'</p></article>';
    }
}
