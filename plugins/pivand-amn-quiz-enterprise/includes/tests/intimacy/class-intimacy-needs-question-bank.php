<?php
namespace PsychAssessments\Tests\Intimacy;

if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Question bank for the Spousal Intimacy Needs Survey (42 items).
 *
 * Source: «تکنیک‌های افزایش صمیمیت در زوج‌درمانی»، صفحات ۵۰ تا ۵۸.
 * The transcription has been checked against the printed book pages 50–58.
 * Physical domain: printed form has only four items 21–24, so C is null.
 */
final class QuestionBank {

    /** @var array|null */
    private static $cache = null;

    private static function file(): string {
        return dirname( __DIR__ ) . '/data/intimacy-needs.draft.json';
    }

    public static function all(): array {
        if ( self::$cache !== null ) {
            return self::$cache;
        }

        $raw = @file_get_contents( self::file() );
        if ( $raw === false ) {
            throw new \RuntimeException( 'Intimacy needs question bank file is missing.' );
        }

        $data = json_decode( $raw, true );
        if ( ! is_array( $data ) ) {
            throw new \RuntimeException( 'Intimacy needs question bank JSON is invalid.' );
        }

        // Structural guards — refuse a broken bank instead of scoring 41/43 items.
        $ids = [];
        foreach ( (array) ( $data['groups'] ?? [] ) as $group ) {
            foreach ( (array) ( $group['questions'] ?? [] ) as $q ) {
                $ids[] = (int) ( $q['id'] ?? 0 );
            }
        }
        foreach ( (array) ( $data['time'] ?? [] ) as $q ) {
            $ids[] = (int) ( $q['id'] ?? 0 );
        }
        sort( $ids );
        if ( $ids !== range( 1, 42 ) ) {
            throw new \RuntimeException( 'Intimacy needs question bank must contain exactly items 1..42.' );
        }

        self::$cache = $data;
        return self::$cache;
    }

    /** @return array<int,string> question id => text */
    public static function questions(): array {
        $data = self::all();
        $out  = [];
        foreach ( (array) $data['groups'] as $group ) {
            foreach ( (array) $group['questions'] as $q ) {
                $out[ (int) $q['id'] ] = (string) $q['text'];
            }
        }
        foreach ( (array) $data['time'] as $q ) {
            $out[ (int) $q['id'] ] = (string) $q['text'];
        }
        ksort( $out );
        return $out;
    }

    /** @return array<int,string> question id => likert|boolean|duration */
    public static function types(): array {
        $data = self::all();
        $out  = [];
        foreach ( (array) $data['groups'] as $group ) {
            foreach ( (array) $group['questions'] as $q ) {
                $out[ (int) $q['id'] ] = 'likert';
            }
        }
        foreach ( (array) $data['time'] as $q ) {
            $id          = (int) $q['id'];
            $out[ $id ]  = (string) ( $q['type'] ?? 'duration' );
        }
        ksort( $out );
        return $out;
    }

    /** @return array<int,array{min:int,max:int,labels:array}> per-question scales */
    public static function options(): array {
        $likert = [
            'min'    => 1,
            'max'    => 10,
            // Source (pp. 50–55): numeric 1..10 with only the endpoints labelled.
            'labels' => [
                1  => 'هیچ',
                2  => '',
                3  => '',
                4  => '',
                5  => '',
                6  => '',
                7  => '',
                8  => '',
                9  => '',
                10 => 'بسیار زیاد',
            ],
        ];
        $boolean = [
            'min'    => 0,
            'max'    => 1,
            'labels' => [ 0 => 'خیر', 1 => 'بله' ],
        ];
        $duration = [ 'min' => 0, 'max' => 1440, 'labels' => [] ];

        $out = [];
        foreach ( self::types() as $id => $type ) {
            if ( $type === 'boolean' ) {
                $out[ $id ] = $boolean;
            } elseif ( $type === 'duration' ) {
                $out[ $id ] = $duration;
            } else {
                $out[ $id ] = $likert;
            }
        }
        return $out;
    }

    /** @return array<int,array{id:string,label:string,intro:string,questions:array}> 9 stages */
    public static function sections(): array {
        $data = self::all();

        $intros = [
            'emotional'    => [
                'label' => 'صمیمیت عاطفی',
                'intro' => 'در این بخش، شدت نیاز شما به صمیمیت عاطفی و میزان تجربه‌ی همدلی، بیان احساسات و گوش‌دادن فعال از سوی همسرتان را بررسی می‌کنیم.',
            ],
            'psychological' => [
                'label' => 'صمیمیت روان‌شناختی',
                'intro' => 'این بخش به اعتماد، امنیت روانی و خودافشایی (در میان گذاشتن مسائل شخصی، ترس‌ها و امیدها) مربوط است.',
            ],
            'intellectual' => [
                'label' => 'صمیمیت عقلانی',
                'intro' => 'این بخش درباره‌ی در میان گذاشتن ایده‌ها، افکار و باورها و احترام به دیدگاه‌های متفاوت است.',
            ],
            'sexual'       => [
                'label' => 'صمیمیت جنسی',
                'intro' => 'این بخش به گفت‌وگو درباره‌ی نیازها و تمایلات جنسی، رضایت و مرزهای فردی مربوط است.',
            ],
            'physical'     => [
                'label' => 'صمیمیت جسمی (غیرجنسی)',
                'intro' => 'این بخش درباره‌ی نزدیکی و ابراز محبت جسمانی غیرجنسی با رضایت طرفین است.',
            ],
            'spiritual'    => [
                'label' => 'صمیمیت معنوی',
                'intro' => 'این بخش درباره‌ی در میان گذاشتن باورها و تجربه‌های معنوی و احترام به ارزش‌های متفاوت است.',
            ],
            'aesthetic'    => [
                'label' => 'صمیمیت زیباشناختی',
                'intro' => 'این بخش درباره‌ی اشتراک تجربه‌های هنری، طبیعت و زیبایی است.',
            ],
            'social'       => [
                'label' => 'صمیمیت اجتماعی ـ تفریحی',
                'intro' => 'این بخش درباره‌ی فعالیت‌های مشترک و تجربه‌های مثبت تفریحی و اجتماعی است.',
            ],
            'time'         => [
                'label' => 'صمیمیت زمانی',
                'intro' => 'این بخش مستقل است و در مجموع سه مؤلفه‌ی اصلی وارد نمی‌شود. مقدار و کیفیت زمان مشترک روزانه را بررسی می‌کند.',
            ],
        ];

        $sections = [];
        foreach ( (array) $data['groups'] as $group ) {
            $id  = (string) $group['id'];
            $qids = array_map( static fn( $q ) => (int) $q['id'], (array) $group['questions'] );
            $sections[] = [
                'id'        => $id,
                'label'     => (string) ( $intros[ $id ]['label'] ?? $group['label'] ),
                'intro'     => (string) ( $intros[ $id ]['intro'] ?? '' ),
                'questions' => $qids,
            ];
        }

        $time_ids = array_map( static fn( $q ) => (int) $q['id'], (array) $data['time'] );
        $sections[] = [
            'id'        => 'time',
            'label'     => $intros['time']['label'],
            'intro'     => $intros['time']['intro'],
            'questions' => $time_ids,
        ];

        return $sections;
    }

    /** @return string[] report order (eight domains; time is separate) */
    public static function domain_order(): array {
        $data = self::all();
        $order = array_map( 'strval', (array) ( $data['report_order'] ?? [] ) );
        if ( count( $order ) !== 8 ) {
            $order = [ 'emotional', 'psychological', 'intellectual', 'sexual', 'spiritual', 'aesthetic', 'social', 'physical' ];
        }
        return $order;
    }

    /** @return array<string,string> domain id => Persian label */
    public static function domain_labels(): array {
        $data = self::all();
        $labels = [];
        foreach ( (array) $data['groups'] as $group ) {
            $labels[ (string) $group['id'] ] = (string) $group['label'];
        }
        return $labels;
    }

    /**
     * Item mapping A..E for each domain (figure 3-1 pattern).
     * For the 7 five-item domains: A=q1, B=q2, C=q3, D=q4, E=q5.
     * Physical has four items in this transcription; C (third slot) is UNKNOWN
     * pending scientific confirmation (null — never guessed).
     *
     * @return array<string,array<int,int|null>>
     */
    public static function map(): array {
        $data = self::all();
        $map  = [];
        foreach ( (array) $data['groups'] as $group ) {
            $ids = array_map( static fn( $q ) => (int) $q['id'], (array) $group['questions'] );
            $id  = (string) $group['id'];
            if ( count( $ids ) === 5 ) {
                $map[ $id ] = $ids;
            } elseif ( count( $ids ) === 4 ) {
                // Working transcription mapping: A=first, B=second, C=unknown, D=third, E=fourth.
                $map[ $id ] = [ $ids[0], $ids[1], null, $ids[2], $ids[3] ];
            } else {
                $map[ $id ] = [ $ids[0] ?? null, $ids[1] ?? null, null, null, null ];
            }
        }
        return $map;
    }

    public static function source_meta(): array {
        $data = self::all();
        return [
            'status' => (string) ( $data['status'] ?? 'draft' ),
            'source' => (string) ( $data['source'] ?? '' ),
            'scale'  => (array) ( $data['scale'] ?? [ 'min' => 1, 'max' => 10 ] ),
        ];
    }
}
