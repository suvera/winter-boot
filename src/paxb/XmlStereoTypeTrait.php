<?php
declare(strict_types=1);

namespace dev\winterframework\paxb;

use dev\winterframework\reflection\ref\RefKlass;
use dev\winterframework\reflection\ref\RefMethod;
use dev\winterframework\reflection\ref\RefProperty;
use TypeError;
use dev\winterframework\exception\code\AttrError;
use dev\winterframework\exception\builtin\WinterTypeError;

trait XmlStereoTypeTrait {

    protected function findName(RefProperty|RefMethod $ref): string {
        if ($ref instanceof RefProperty) {
            return $ref->getName();
        } else {
            $name = $ref->getShortName();

            $set = substr($name, 0, 3);
            if ($set == 'set' || $set == 'get') {
                $name = substr($name, 3);
                $name[0] = strtolower($name[0]);
            }

            return $name;
        }
    }

    protected function validateValueAdapter(string $class, string $attrName): void {
        $adapterCls = RefKlass::getInstance($class);
        if (!$adapterCls->implementsInterface(XmlValueAdapter::class)) {
            throw new WinterTypeError('#[' . $attrName . '] attribute "valueAdapter" must implements "XmlValueAdapter" '
                . ', but it is not "' . $class . '"')->withWinterErrorCode(AttrError::MUST_IMPLEMENT_INTERFACE);
        }
        if (!$adapterCls->isInstantiable()) {
            throw new WinterTypeError('#[' . $attrName . '] attribute "valueAdapter" must be Instantiable, '
                . 'interface/abstract class given "' . $class . '"')
                ->withWinterErrorCode(AttrError::MUST_BE_INSTANTIABLE);
        }
    }
}