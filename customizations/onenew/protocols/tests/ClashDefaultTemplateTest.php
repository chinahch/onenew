<?php

namespace Tests\Feature\Onenew;

use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

final class ClashDefaultTemplateTest extends TestCase
{
    public function test_default_clashmeta_template_is_installed_and_valid(): void
    {
        $source = '/opt/onenew/protocols/rules/default.clashmeta.yaml';
        $this->assertFileExists($source);
        $this->assertFileEquals($source, base_path('resources/rules/custom.clashmeta.yaml'));
        $this->assertFileEquals($source, base_path('resources/rules/custom.clash.yaml'));
        $this->assertFileExists(base_path('resources/rules/custom.stash.yaml'));

        $parsed = Yaml::parseFile($source);
        $this->assertTrue($parsed['ipv6'] ?? false);
        $this->assertFalse($parsed['dns']['ipv6'] ?? true);
        $this->assertContains('https://223.5.5.5/dns-query', $parsed['dns']['nameserver-policy']['geosite:cn,private'] ?? []);
        $this->assertContains('+.msftconnecttest.com', $parsed['dns']['fake-ip-filter'] ?? []);

        $rules = $parsed['rules'] ?? [];
        $this->assertSame(count($rules), count(array_unique($rules)));
        $this->assertLessThan(
            array_search('DOMAIN-SUFFIX,microsoft.com,DIRECT', $rules, true),
            array_search('DOMAIN-SUFFIX,copilot.microsoft.com,Proxy', $rules, true)
        );
        $this->assertLessThan(
            array_search('GEOSITE,cn,DIRECT', $rules, true),
            array_search('DOMAIN-SUFFIX,chatgpt.com,Proxy', $rules, true)
        );
        $this->assertSame('MATCH,Proxy', end($rules));
    }
}
