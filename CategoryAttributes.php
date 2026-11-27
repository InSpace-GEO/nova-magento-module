<?php
namespace InSpace\Nova;

use Magento\Catalog\Model\Category;

final class CategoryAttributes
{
    /** The native attribute ID keeps a recreated attribute distinct from its predecessor. */
    public static function fields(Category $category, int $store): array
    {
        $fields = [];
        foreach ($category->getAttributes() as $attribute) {
            $type = $attribute->getBackendType();
            if (!$attribute->getIsUserDefined() || !$attribute->getIsVisible() || !$attribute->isScopeStore()
                || $attribute->getIsRequired() || $attribute->getIsUnique()
                || ($attribute->getBackendModel() && $attribute->getBackendModel() !== \Magento\Catalog\Model\Attribute\Backend\DefaultBackend::class)
                || $attribute->getSourceModel() || $attribute->getFrontendClass() || $attribute->getIsWysiwygEnabled()
                || !in_array($attribute->getFrontendInput(),['text','textarea'],true)
                || !in_array($type,['varchar','text'],true)) { continue; }
            $code = $attribute->getAttributeCode();
            $handle = 'attribute:'.$type.':'.$attribute->getId().':'.$code;
            $fields[$handle] = ['code'=>$code,'label'=>(string)($attribute->getStoreLabel($store) ?: $code)];
        }
        ksort($fields,SORT_STRING);
        return $fields;
    }
}
