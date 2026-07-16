<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class CV_AID_Log_Reader {

    public static function get_log_path() {
        if ( defined( 'WP_DEBUG_LOG' ) && is_string( WP_DEBUG_LOG ) ) {
            return WP_DEBUG_LOG;
        }
        $default = WP_CONTENT_DIR . '/debug.log';
        return file_exists( $default ) ? $default : false;
    }

    /**
     * Reads the last N lines of the log using reverse chunk-based reading.
     *
     * Reads in 8KB chunks from the end of the file instead of byte-by-byte,
     * which is orders of magnitude faster on large files. A hard cap
     * ($max_bytes) prevents worst-case files (e.g. one giant line with no
     * newlines, or huge stack-trace dumps) from causing an unbounded scan
     * that could hit max_execution_time on shared hosting.
     *
     * @param int $lines      Number of lines to return.
     * @param int $chunk_size Bytes read per iteration.
     * @param int $max_bytes  Hard cap on how far back into the file we will search.
     * @return array|false
     */
    public static function read_last_lines( $lines = 50, $chunk_size = 8192, $max_bytes = 5242880 ) {
        $file_path = self::get_log_path();
        if ( ! $file_path || ! is_readable( $file_path ) ) return false;

        $file = fopen( $file_path, 'r' );
        if ( ! $file ) return false;

        fseek( $file, 0, SEEK_END );
        $filesize = ftell( $file );

        // Empty file - nothing to read.
        if ( $filesize === 0 ) {
            fclose( $file );
            return array();
        }

        $pos           = $filesize;
        $buffer        = '';
        $newline_count = 0;

        // We need $lines + 1 newlines to guarantee $lines complete lines
        // (the boundary newline plus one per additional line).
        while ( $pos > 0 && $newline_count <= $lines && ( $filesize - $pos ) < $max_bytes ) {
            $read_size = min( $chunk_size, $pos );
            $pos      -= $read_size;

            fseek( $file, $pos );
            $chunk = fread( $file, $read_size );
            if ( $chunk === false ) break;

            $newline_count += substr_count( $chunk, "\n" );
            $buffer         = $chunk . $buffer;
        }

        fclose( $file );

        $all_lines = explode( "\n", $buffer );

        // If we bailed out early due to the byte cap without finding enough
        // lines, the first "line" in the buffer is a partial line - drop it
        // so we don't show a truncated/garbled entry.
        if ( $pos > 0 && count( $all_lines ) > 0 ) {
            array_shift( $all_lines );
        }

        return array_filter( array_slice( $all_lines, -$lines ) );
    }
}
