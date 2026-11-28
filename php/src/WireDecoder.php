<?php

declare(strict_types=1);

namespace Sfpurs\ExpressionLanguage;

use Symfony\Component\ExpressionLanguage\Node;
use Symfony\Component\ExpressionLanguage\Token;
use Symfony\Component\ExpressionLanguage\TokenStream;

/**
 * Decodes compact PureScript wire payloads into Symfony TokenStream and Node trees
 * when full Symfony AST object compatibility is required.
 */
final class WireDecoder
{
    private const TOKEN_TYPES = [
        'E' => Token::EOF_TYPE,
        'N' => Token::NAME_TYPE,
        'D' => Token::NUMBER_TYPE,
        'S' => Token::STRING_TYPE,
        'O' => Token::OPERATOR_TYPE,
        'P' => Token::PUNCTUATION_TYPE,
    ];

    public static function decodeTokenStream(string $payload): TokenStream
    {
        $pos = 0;
        $expression = self::readLenStr($payload, $pos);
        $count = (int) self::readUntil($payload, $pos, ';');
        $tokens = [];

        for ($i = 0; $i < $count; ++$i) {
            $kindTag = $payload[$pos++];
            ++$pos; // ','
            $cursor = (int) self::readUntil($payload, $pos, ',');
            $valTag = $payload[$pos++];
            $value = match ($valTag) {
                'N' => self::skipNull($pos),
                'I' => (int) self::readUntil($payload, $pos, ';'),
                'F' => (float) self::readUntil($payload, $pos, ';'),
                'S' => self::readLenStr($payload, $pos),
                default => throw new \RuntimeException(\sprintf('Unknown token value tag "%s".', $valTag)),
            };
            $tokens[] = new Token(self::TOKEN_TYPES[$kindTag], $value, $cursor);
        }

        return new TokenStream($tokens, $expression);
    }

    /**
     * @return array{node: Node\Node, variables: array<string, int|null>, functions: list<string>}
     */
    public static function decodeAst(string $payload): array
    {
        $pos = 0;
        $varCount = (int) self::readUntil($payload, $pos, ';');
        $variables = [];

        for ($i = 0; $i < $varCount; ++$i) {
            $name = self::readLenStr($payload, $pos);
            $tag = $payload[$pos++];
            if ('N' === $tag) {
                ++$pos; // ';'
                $variables[$name] = null;
            } else {
                $variables[$name] = (int) self::readUntil($payload, $pos, ';');
            }
        }

        /** @var list<string> $calledFunctions */
        $calledFunctions = [];
        $node = self::readExpr($payload, $pos, $calledFunctions);

        return [
            'node' => $node,
            'variables' => $variables,
            'functions' => $calledFunctions,
        ];
    }

    /**
     * @param list<string> $calledFunctions
     */
    private static function readExpr(string $s, int &$pos, array &$calledFunctions): Node\Node
    {
        $tag = $s[$pos++];

        return match ($tag) {
            'c' => self::readConst($s, $pos),
            'n' => new Node\NameNode(self::readLenStr($s, $pos)),
            'q' => new Node\NullCoalescedNameNode(self::readLenStr($s, $pos)),
            'u' => self::readUnary($s, $pos, $calledFunctions),
            'b' => self::readBinary($s, $pos, $calledFunctions),
            't' => self::readConditional($s, $pos, $calledFunctions),
            'v' => self::readShortConditional($s, $pos, $calledFunctions),
            'z' => self::readNullCoalesce($s, $pos, $calledFunctions),
            'a' => self::readArray($s, $pos, $calledFunctions),
            'f' => self::readFunction($s, $pos, $calledFunctions),
            'g' => self::readGetAttr($s, $pos, $calledFunctions),
            default => throw new \RuntimeException(\sprintf('Unknown AST tag "%s" at offset %d.', $tag, $pos)),
        };
    }

    private static function readConst(string $s, int &$pos): Node\ConstantNode
    {
        $sub = $s[$pos++];

        return match ($sub) {
            'N' => new Node\ConstantNode(self::skipNull($pos)),
            'T' => new Node\ConstantNode(self::skipBool($pos, true)),
            'F' => new Node\ConstantNode(self::skipBool($pos, false)),
            'I' => new Node\ConstantNode((int) self::readUntil($s, $pos, ';')),
            'D' => new Node\ConstantNode((float) self::readUntil($s, $pos, ';')),
            'S' => new Node\ConstantNode(self::readLenStr($s, $pos)),
            default => throw new \RuntimeException(\sprintf('Unknown constant tag "%s".', $sub)),
        };
    }

    /**
     * @param list<string> $calledFunctions
     */
    private static function readUnary(string $s, int &$pos, array &$calledFunctions): Node\UnaryNode
    {
        $op = self::readLenStr($s, $pos);

        return new Node\UnaryNode($op, self::readExpr($s, $pos, $calledFunctions));
    }

    /**
     * @param list<string> $calledFunctions
     */
    private static function readBinary(string $s, int &$pos, array &$calledFunctions): Node\BinaryNode
    {
        $op = self::readLenStr($s, $pos);
        $left = self::readExpr($s, $pos, $calledFunctions);
        $right = self::readExpr($s, $pos, $calledFunctions);

        return new Node\BinaryNode($op, $left, $right);
    }

    /**
     * @param list<string> $calledFunctions
     */
    private static function readConditional(string $s, int &$pos, array &$calledFunctions): Node\ConditionalNode
    {
        $cond = self::readExpr($s, $pos, $calledFunctions);
        $then = self::readExpr($s, $pos, $calledFunctions);
        $else = self::readExpr($s, $pos, $calledFunctions);

        return new Node\ConditionalNode($cond, $then, $else);
    }

    /**
     * @param list<string> $calledFunctions
     */
    private static function readShortConditional(string $s, int &$pos, array &$calledFunctions): Node\ConditionalNode
    {
        $cond = self::readExpr($s, $pos, $calledFunctions);
        $else = self::readExpr($s, $pos, $calledFunctions);

        return new Node\ConditionalNode($cond, $cond, $else);
    }

    /**
     * @param list<string> $calledFunctions
     */
    private static function readNullCoalesce(string $s, int &$pos, array &$calledFunctions): Node\NullCoalesceNode
    {
        $left = self::readExpr($s, $pos, $calledFunctions);
        $right = self::readExpr($s, $pos, $calledFunctions);

        return new Node\NullCoalesceNode($left, $right);
    }

    /**
     * @param list<string> $calledFunctions
     */
    private static function readArray(string $s, int &$pos, array &$calledFunctions): Node\ArrayNode
    {
        $count = (int) self::readUntil($s, $pos, ';');
        $arr = new Node\ArrayNode();
        $expectedIdx = 0;

        for ($i = 0; $i < $count; ++$i) {
            $k = self::readExpr($s, $pos, $calledFunctions);
            $v = self::readExpr($s, $pos, $calledFunctions);
            if ($k instanceof Node\ConstantNode && $k->attributes['value'] === $expectedIdx) {
                $arr->addElement($v);
                ++$expectedIdx;
            } else {
                $arr->addElement($v, $k);
            }
        }

        return $arr;
    }

    /**
     * @param list<string> $calledFunctions
     */
    private static function readFunction(string $s, int &$pos, array &$calledFunctions): Node\FunctionNode
    {
        $name = self::readLenStr($s, $pos);
        $calledFunctions[] = $name;
        $count = (int) self::readUntil($s, $pos, ';');
        $args = [];

        for ($i = 0; $i < $count; ++$i) {
            $args[] = self::readExpr($s, $pos, $calledFunctions);
        }

        return new Node\FunctionNode($name, new Node\Node($args));
    }

    /**
     * @param list<string> $calledFunctions
     */
    private static function readGetAttr(string $s, int &$pos, array &$calledFunctions): Node\GetAttrNode
    {
        $kTag = $s[$pos++];
        $isNullSafe = '1' === $s[$pos++];
        $target = self::readExpr($s, $pos, $calledFunctions);

        if ('A' === $kTag) {
            $attr = self::readExpr($s, $pos, $calledFunctions);
            $type = Node\GetAttrNode::ARRAY_CALL;
            $arrNullSafe = $isNullSafe;
        } else {
            $name = self::readLenStr($s, $pos);
            $attr = new Node\ConstantNode($name, true, $isNullSafe);
            $type = 'M' === $kTag ? Node\GetAttrNode::METHOD_CALL : Node\GetAttrNode::PROPERTY_CALL;
            $arrNullSafe = false;
        }

        $argCount = (int) self::readUntil($s, $pos, ';');
        $arguments = new Node\ArgumentsNode();
        for ($i = 0; $i < $argCount; ++$i) {
            $arguments->addElement(self::readExpr($s, $pos, $calledFunctions));
        }

        return new Node\GetAttrNode($target, $attr, $arguments, $type, $arrNullSafe);
    }

    private static function skipNull(int &$pos): null
    {
        ++$pos; // ';'

        return null;
    }

    private static function skipBool(int &$pos, bool $val): bool
    {
        ++$pos; // ';'

        return $val;
    }

    private static function readUntil(string $s, int &$pos, string $delim): string
    {
        $end = \strpos($s, $delim, $pos);
        if (false === $end) {
            throw new \RuntimeException(\sprintf('Missing delimiter "%s" at offset %d.', $delim, $pos));
        }
        $val = \substr($s, $pos, $end - $pos);
        $pos = $end + 1;

        return $val;
    }

    private static function readLenStr(string $s, int &$pos): string
    {
        $len = (int) self::readUntil($s, $pos, ':');
        $val = \substr($s, $pos, $len);
        $pos += $len;

        return $val;
    }
}
