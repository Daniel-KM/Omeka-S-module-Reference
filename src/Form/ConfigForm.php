<?php declare(strict_types=1);

namespace Reference\Form;

use Laminas\Form\Element;
use Laminas\Form\Form;

class ConfigForm extends Form
{
    public function init(): void
    {
        $this
            ->add([
                'name' => 'reference_cache_lifetime',
                'type' => Element\Number::class,
                'options' => [
                    'label' => 'Lifetime of the cache of the slow references (hours)', // @translate
                    'info' => 'On a big base, the references of the blocks and pages are kept when they take more than one second to compute, then refreshed in background. Set 0 to disable the cache.', // @translate
                ],
                'attributes' => [
                    'id' => 'reference_cache_lifetime',
                    'min' => 0,
                    'step' => 1,
                ],
            ])
            ->add([
                'name' => 'reference_cache_clear',
                'type' => Element\Submit::class,
                'options' => [
                    'label' => 'Clear the cache', // @translate
                ],
                'attributes' => [
                    'id' => 'reference_cache_clear',
                    'value' => 'Clear the cache', // @translate
                ],
            ]);

        $this->getInputFilter()
            ->add([
                'name' => 'reference_cache_lifetime',
                'required' => false,
            ]);
    }
}
