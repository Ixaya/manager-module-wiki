<?php

/**
 * The search forced onto the `LIKE` strategy, to prove what the degraded path
 * claims. Required at runtime by WikiSearchLibTest: the parent class only
 * exists once the framework has loaded the library.
 */
final class Wiki_search_lib_like_probe extends Wiki_search_lib
{
	public function engine(): string
	{
		return self::ENGINE_LIKE;
	}

	public function degraded_reason(): string
	{
		return 'forced by the test';
	}
}
