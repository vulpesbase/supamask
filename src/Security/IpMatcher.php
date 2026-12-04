<?php

namespace Supamask\Security;

use InvalidArgumentException;

/** Validates, normalizes, and matches exact IP and CIDR identities. */
class IpMatcher
{
    /** Normalize a valid IPv4 or IPv6 address using its packed representation. */
    public function normalizeAddress(string $ip): string
    {
        $packed = @inet_pton($ip);
        if ($packed === false) {
            throw new InvalidArgumentException('Invalid IP address.');
        }

        $normalized = inet_ntop($packed);
        if (!is_string($normalized)) {
            throw new InvalidArgumentException('Invalid IP address.');
        }

        return strtolower($normalized);
    }

    /** Normalize a CIDR to its canonical network address and decimal prefix. */
    public function normalizeCidr(string $cidr): string
    {
        if (substr_count($cidr, '/') !== 1) {
            throw new InvalidArgumentException('Invalid CIDR notation.');
        }

        [$address, $prefixText] = explode('/', $cidr, 2);
        if ($address === '' || !preg_match('/^[0-9]+$/D', $prefixText)) {
            throw new InvalidArgumentException('Invalid CIDR notation.');
        }

        $normalizedAddress = $this->normalizeAddress($address);
        $packed = inet_pton($normalizedAddress);
        if ($packed === false) {
            throw new InvalidArgumentException('Invalid CIDR address.');
        }

        $totalBits = strlen($packed) * 8;
        $prefix = (int) $prefixText;
        if ($prefix < 0 || $prefix > $totalBits) {
            throw new InvalidArgumentException('CIDR prefix is out of range.');
        }

        $fullBytes = intdiv($prefix, 8);
        $remainingBits = $prefix % 8;
        $network = $packed;

        if ($remainingBits > 0) {
            $mask = (0xFF << (8 - $remainingBits)) & 0xFF;
            $network[$fullBytes] = chr(ord($network[$fullBytes]) & $mask);
            $fullBytes++;
        }

        for ($index = $fullBytes, $length = strlen($network); $index < $length; $index++) {
            $network[$index] = "\0";
        }

        $networkAddress = inet_ntop($network);
        if (!is_string($networkAddress)) {
            throw new InvalidArgumentException('Invalid CIDR address.');
        }

        return strtolower($networkAddress) . '/' . $prefix;
    }

    /** Normalize either one exact address or an explicitly supplied CIDR. */
    public function normalizeIdentity(string $identity): string
    {
        return str_contains($identity, '/')
            ? $this->normalizeCidr($identity)
            : $this->normalizeAddress($identity);
    }

    public function matches(string $ip, string $rule): bool
    {
        try {
            return $this->matchesStoredIdentity($ip, $this->normalizeIdentity($rule));
        } catch (InvalidArgumentException) {
            return false;
        }
    }

    /**
     * Match a stored canonical identity, throwing if that identity is invalid
     * or non-canonical. Each stored rule is parsed only once per evaluation.
     */
    public function matchesStoredIdentity(string $ip, string $identity): bool
    {
        if (!str_contains($identity, '/')) {
            $packedRule = @inet_pton($identity);
            $canonical = is_string($packedRule) ? strtolower((string) inet_ntop($packedRule)) : '';
            if ($packedRule === false || $canonical !== $identity) {
                throw new InvalidArgumentException('Stored IP identity is invalid or non-canonical.');
            }

            $packedIp = @inet_pton($ip);
            return is_string($packedIp) && strlen($packedIp) === strlen($packedRule) && $packedIp === $packedRule;
        }

        if (substr_count($identity, '/') !== 1) {
            throw new InvalidArgumentException('Stored CIDR identity is invalid or non-canonical.');
        }
        [$network, $prefixText] = explode('/', $identity, 2);
        if (!preg_match('/^(0|[1-9][0-9]*)$/D', $prefixText)) {
            throw new InvalidArgumentException('Stored CIDR prefix is invalid or non-canonical.');
        }

        $packedNetwork = @inet_pton($network);
        if ($packedNetwork === false) {
            throw new InvalidArgumentException('Stored CIDR network is invalid.');
        }
        $prefix = (int) $prefixText;
        $totalBits = strlen($packedNetwork) * 8;
        if ($prefix < 0 || $prefix > $totalBits) {
            throw new InvalidArgumentException('Stored CIDR prefix is out of range.');
        }

        $canonicalNetwork = $packedNetwork;
        $fullBytes = intdiv($prefix, 8);
        $remainingBits = $prefix % 8;
        if ($remainingBits > 0) {
            $mask = (0xFF << (8 - $remainingBits)) & 0xFF;
            $canonicalNetwork[$fullBytes] = chr(ord($canonicalNetwork[$fullBytes]) & $mask);
            $fullBytes++;
        }
        for ($index = $fullBytes, $length = strlen($canonicalNetwork); $index < $length; $index++) {
            $canonicalNetwork[$index] = "\0";
        }

        $canonicalAddress = inet_ntop($canonicalNetwork);
        if (!is_string($canonicalAddress) || strtolower($canonicalAddress) . '/' . $prefix !== $identity) {
            throw new InvalidArgumentException('Stored CIDR identity is non-canonical.');
        }

        $packedIp = @inet_pton($ip);
        if ($packedIp === false || strlen($packedIp) !== strlen($packedNetwork)) {
            return false;
        }

        $fullBytes = intdiv($prefix, 8);
        $remainingBits = $prefix % 8;
        if ($fullBytes > 0 && substr($packedIp, 0, $fullBytes) !== substr($packedNetwork, 0, $fullBytes)) {
            return false;
        }
        if ($remainingBits === 0) {
            return true;
        }

        $mask = (0xFF << (8 - $remainingBits)) & 0xFF;
        return (ord($packedIp[$fullBytes]) & $mask) === (ord($packedNetwork[$fullBytes]) & $mask);
    }
}
