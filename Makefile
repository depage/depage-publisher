RM = rm -rf

all: test

test: vendor/bin/phpunit
	vendor/bin/phpunit --configuration Tests/PhpUnit.xml Tests/

vendor/bin/phpunit: composer.json
	composer install

clean:
	$(RM) vendor Tests/.phpunit.cache Tests/Report

.PHONY: all test clean
