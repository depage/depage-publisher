RM = rm -rf

all: test

test:
	mkdir -p cache
	vendor/bin/phpunit --configuration PhpUnit.xml .

clean:
	$(RM) Report cache .phpunit.cache
