<?php
declare(strict_types=1);

/** Exact finite SQL families for the paired callback fixture; no server or HTTP client. */
final class V096Db extends V30501Db {
    public bool $rebind_on_trade_read = false;
    public bool $serialized_held = false;
    public bool $current_read_after_lock = false;
    /** 訂單時間軸的替身，以 event_id 去重；與業務資料表分開，才能斷言「只多這一筆」。 */
    public array $timeline = [];

    private function fixture_error( string $sql = '' ): never {
        fwrite( STDERR, 'HARNESS unexpected callback SQL family ' . preg_replace( '/\s+/', ' ', $sql ) . "\n" );
        throw new RuntimeException( 'HARNESS unexpected callback SQL family' );
    }

    private function literal( string $sql, string $field ): ?string {
        return preg_match( "/(?:BINARY )?" . preg_quote( $field, '/' ) . " = '([^']*)'/", $sql, $m ) ? $m[1] : null;
    }

    public function get_var( string $sql ): string|null {
        if ( $this->fail_read ) { $this->last_error = 'fixture storage unavailable'; return null; }
        if ( preg_match( "/SHOW TABLES LIKE '(wp_ys_ec_[a-z_]+)'/", $sql, $m ) ) { return array_key_exists( $m[1], $this->tables ) ? $m[1] : null; }
        if ( preg_match( '/SELECT (id|order_id) FROM (wp_ys_ec_[a-z_]+) WHERE /', $sql, $m ) ) {
            $rows = $this->get_results( preg_replace( '/SELECT (?:id|order_id) FROM /', 'SELECT * FROM ', $sql, 1 ) );
            return is_array( $rows ) && [] !== $rows ? (string) $rows[0]->{$m[1]} : null;
        }
        try {
            $value = parent::get_var( $sql );
            if ( str_contains( $sql, 'SELECT GET_LOCK(' ) && '1' === $value ) { $this->serialized_held = true; \v096_event( 'lock' ); }
            if ( str_contains( $sql, 'SELECT RELEASE_LOCK(' ) && '1' === $value ) { $this->serialized_held = false; \v096_event( 'unlock' ); }
            return $value;
        }
        catch ( Throwable $error ) { fwrite( STDERR, "HARNESS unmodelled companion scalar read\n" ); throw $error; }
    }

    public function get_results( string $sql ): array|false {
        if ( $this->fail_read ) { $this->last_error = 'fixture storage unavailable'; return false; }
        if ( ! preg_match( '/FROM (wp_ys_ec_[a-z_]+) WHERE (?:BINARY|\(BINARY|provider|merchant_trade_no)/', $sql, $table ) ) {
            if ( $this->serialized_held && str_contains( $sql, 'shipping_label_attempts WHERE order_id =' ) ) {
                if ( ! $this->current_read_after_lock ) { \v096_event( 'current_after_lock' ); }
                $this->current_read_after_lock = true;
            }
            try { return parent::get_results( $sql ); }
            catch ( Throwable $error ) { fwrite( STDERR, "HARNESS unmodelled companion row read\n" ); throw $error; }
        }
        $this->sql_log[] = $sql;
        $provider = $this->literal( $sql, 'provider' ); $number = $this->literal( $sql, 'provider_trade_no' ); $trade = $this->literal( $sql, 'merchant_trade_no' );
        $linked = preg_match( '/OR label_id = ([0-9]+)/', $sql, $m ) ? (int) $m[1] : 0;
        $order = preg_match( '/AND order_id = ([0-9]+)/', $sql, $m ) ? (int) $m[1] : 0;
        $related = str_contains( $sql, ' OR BINARY merchant_trade_no' );
        $rows = array_values( array_filter( $this->tables[ $table[1] ] ?? [], static function ( $row ) use ( $provider, $number, $trade, $linked, $order, $related ): bool {
            if ( $related ) { return ( ( $row->provider ?? null ) === $provider && ( ( $row->provider_trade_no ?? null ) === $number || ( $row->merchant_trade_no ?? null ) === $trade ) )
                || ( $linked > 0 && (int) ( $row->label_id ?? 0 ) === $linked ); }
            return ( null === $provider || ( $row->provider ?? null ) === $provider ) && ( null === $number || ( $row->provider_trade_no ?? null ) === $number )
                && ( null === $trade || ( $row->merchant_trade_no ?? null ) === $trade ) && ( 0 === $order || (int) $row->order_id === $order );
        } ) );
        if ( $this->rebind_on_trade_read && str_contains( $sql, 'WHERE BINARY merchant_trade_no' ) ) { $this->rebind_on_trade_read = false; $this->dbh = (object) []; }
        return $rows;
    }

    public function get_row( string $sql ): object|false|null {
        if ( $this->fail_read ) { $this->last_error = 'fixture storage unavailable'; return false; }
        if ( preg_match( '/FROM (wp_ys_ec_orders|wp_ys_ec_shipping_labels) WHERE id = ([0-9]+)$/', $sql, $m ) ) {
            foreach ( $this->tables[ $m[1] ] as $row ) { if ( (int) $row->id === (int) $m[2] ) { return clone $row; } }
            return null;
        }
        // 核心以 home 網址組訂單鎖的名稱；這個站沒有設定站台鎖。
        if ( preg_match( "/FROM wp_options WHERE option_name = '(home|ys_ec_site_lock)'/", $sql, $m ) ) { return 'home' === $m[1] ? (object) [ 'option_value' => 'https://fixture.test' ] : null; }
        if ( str_contains( $sql, 'LEFT JOIN' ) ) {
            if ( ! preg_match( '/WHERE l.order_id = ([0-9]+)/', $sql, $m ) ) { $this->fixture_error( $sql ); }
            $order = (int) $m[1]; $cut = preg_match( '/l.id > ([0-9]+)/', $sql, $m ) ? (int) $m[1] : 0;
            $rows = array_filter( $this->tables['wp_ys_ec_shipping_labels'], function ( $label ) use ( $order, $cut ): bool {
                if ( (int) $label->order_id !== $order || (int) $label->id <= $cut ) { return false; }
                foreach ( $this->tables['wp_ys_ec_shipping_label_attempts'] as $attempt ) { if ( (int) ( $attempt->label_id ?? 0 ) === (int) $label->id ) { return false; } }
                return true;
            } );
            usort( $rows, static fn( $a, $b ): int => (int) $b->id <=> (int) $a->id );
            return [] === $rows ? null : clone $rows[0];
        }
        if ( str_contains( $sql, 'WHERE order_id =' ) && str_contains( $sql, 'shipping_labels' ) ) {
            if ( ! preg_match( '/WHERE order_id = ([0-9]+)/', $sql, $m ) ) { $this->fixture_error( $sql ); }
            $order = (int) $m[1]; $cut = preg_match( '/AND id > ([0-9]+)/', $sql, $m ) ? (int) $m[1] : 0;
            $rows = array_filter( $this->tables['wp_ys_ec_shipping_labels'], static fn( $row ): bool => (int) $row->order_id === $order && (int) $row->id > $cut
                && 0 === (int) $row->is_cancelled && 'cancelled' !== $row->status );
            usort( $rows, static fn( $a, $b ): int => strcmp( $b->created_at, $a->created_at ) ?: (int) $b->id <=> (int) $a->id );
            return [] === $rows ? null : clone $rows[0];
        }
        if ( str_contains( $sql, 'WHERE BINARY' ) || str_contains( $sql, 'WHERE provider =' ) ) {
            $rows = $this->get_results( $sql ); return is_array( $rows ) && [] !== $rows ? clone $rows[0] : null;
        }
        $this->fixture_error( $sql );
    }

    /** 只認得本外掛送出的逐位元條件更新：UPDATE 表 SET 欄=值 WHERE 欄=值 AND …。 */
    public function query( string $sql ): int|false {
        $this->last_error = '';
        if ( ! $this->serialized_held || ! preg_match( '/\AUPDATE (wp_ys_ec_orders|wp_ys_ec_shipping_labels) SET (.+) WHERE (.+)\z/s', $sql, $parts ) ) { $this->fixture_error( $sql ); }
        $literal = "'(?:[^']|'')*'|NULL|-?[0-9]+";
        $value = static fn( string $text ): string|null => 'NULL' === $text ? null : ( "'" === $text[0] ? str_replace( "''", "'", substr( $text, 1, -1 ) ) : $text );
        $set = $where = [];
        if ( preg_match_all( "/`([a-z_]+)` = ({$literal})(?:, |\\z)/", $parts[2], $matches, PREG_SET_ORDER ) ) { foreach ( $matches as $m ) { $set[ $m[1] ] = $value( $m[2] ); } }
        $rest = preg_replace_callback( "/(?:CAST\\(`([a-z_]+)` AS BINARY\\) = CAST\\(({$literal}) AS BINARY\\)|`([a-z_]+)` = ([0-9]+)|`([a-z_]+)` IS (NULL))(?: AND |\\z)/",
            static function ( array $m ) use ( &$where, $value ): string {
                // 三種條件各佔兩個群組：逐位元相等、數字相等、IS NULL。
                for ( $i = 1; $i < 6; $i += 2 ) { if ( '' !== ( $m[ $i ] ?? '' ) ) { $where[ $m[ $i ] ] = $value( $m[ $i + 1 ] ); } }
                return '';
            }, $parts[3] );
        if ( [] === $set || [] === $where || '' !== $rest ) { $this->fixture_error( $sql ); }
        foreach ( $this->tables[ $parts[1] ] as $index => $row ) {
            foreach ( $where as $column => $expected ) {
                $actual = $row->{$column} ?? null;
                if ( null === $expected || null === $actual ? $actual !== $expected : (string) $actual !== $expected ) { continue 2; }
            }
            $this->tables[ $parts[1] ][ $index ] = (object) array_replace( (array) $row, $set );
            \v096_event( 'wp_ys_ec_orders' === $parts[1] ? 'scalar_persist' : 'label_persist' );
            return 1;
        }
        return 0;
    }
}
