<?php
/**
 * config.php
 *
 * @category SPA
 * @author Андрей Новиков <andrey (at) novikov (dot) be>
 * @data 07/12/2015
 *
 */
namespace Application;

return array(
    'app' => 'http://localhost',
    'basedir' => __DIR__,
    'view' => __DIR__.'/Application/view/',
    '404' => '404.phtml',
    // вызывается как $this->cfg->route($opt) — с одним аргументом (прежняя сигнатура ($app, $path) давала ArgumentCountError)
    'route' => function(array $opt = [])
    {
        return null;
    },
    'mail'=>['from'=>'andrey@novikov.be']
);
?>