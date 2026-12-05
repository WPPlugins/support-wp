<?php

class SUPPORT_WP_JWT {

    private static function base64url_encode($data) {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }

    private static function base64url_decode($data) {
        return base64_decode(strtr($data, '-_', '+/'));
    }

    public static function decode($jwt, $secret) {
        $parts = explode('.', $jwt);
        if (count($parts) !== 3) {
            throw new Exception('Invalid JWT format');
        }

        [$header, $payload, $signature] = $parts;

        $valid_signature = self::base64url_encode(
            hash_hmac(
                'sha256',
                "$header.$payload",
                $secret,
                true
            )
        );

        if (!hash_equals($valid_signature, $signature)) {
            throw new Exception('Invalid signature');
        }

        $payload = json_decode(self::base64url_decode($payload), true);
        if (!$payload) {
            throw new Exception('Invalid payload');
        }

        // exp is mandatory: a token without it would stay valid forever
        // a JSON number (int, or float e.g. from Date.now() / 1000) – no strings
        // such as "1e20", which would overflow the int cast below
        $exp = $payload['exp'] ?? null;
        if (!is_int($exp) && !(is_float($exp) && is_finite($exp) && $exp < PHP_INT_MAX)) {
            throw new Exception('JWT exp missing');
        }
        $payload['exp'] = (int) $exp;

        if (time() > (int) $payload['exp']) {
            throw new Exception('JWT expired');
        }

        return $payload;
    }

    public static function encode($payload, $secret) {
        $header = self::base64url_encode(json_encode([
            'alg' => 'HS256',
            'typ' => 'JWT',
        ]));

        $body = self::base64url_encode(json_encode($payload));
        $signature = self::base64url_encode(
            hash_hmac('sha256', "$header.$body", $secret, true)
        );

        return "$header.$body.$signature";
    }
}
