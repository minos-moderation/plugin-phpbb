<?php

namespace minos\moderation\tests\Fake;

use minos\moderation\service\transport_interface;

/**
 * The gateway as the tests script it: every request is recorded, and each gets the next
 * scripted answer, or `202` accepting every item when the script is empty. A scripted answer
 * may be a function of the ids the request carries.
 */
class RecordingTransport implements transport_interface
{
	/** @var array<int,array{url:string,headers:array<string,string>,body:string,timeout:int}> */
	public $requests = array();

	/** @var array<int,array{status:int,body:string}|callable|null> */
	public $script = array();

	public function post($url, array $headers, $body, $timeout_s)
	{
		$this->requests[] = array('url' => $url, 'headers' => $headers, 'body' => $body, 'timeout' => $timeout_s);
		$ids = array();
		$decoded = json_decode($body, true);
		foreach (is_array($decoded) && isset($decoded['elementy']) ? $decoded['elementy'] : array() as $item)
		{
			$ids[] = $item['id'];
		}
		if ($this->script)
		{
			$answer = array_shift($this->script);
			return is_callable($answer) ? $answer($ids) : $answer;
		}
		// Unscripted: the gateway counts a report, confirms a withdrawal, accepts a post.
		if (substr($url, -strlen('/zgloszenia/wycofanie')) === '/zgloszenia/wycofanie')
		{
			return array('status' => 200, 'body' => json_encode(array('wycofano' => true)));
		}
		if (substr($url, -strlen('/zgloszenia')) === '/zgloszenia')
		{
			return array('status' => 200, 'body' => json_encode(array('zliczone' => true, 'przekazanie' => 'przekazane')));
		}
		return array('status' => 202, 'body' => json_encode(array('przyjete' => $ids)));
	}

	/**
	 * Scripts a refusal in the gateway's shape.
	 *
	 * @param int      $status
	 * @param string   $code
	 * @param int|null $retry_after
	 * @param int|null $element
	 * @return void
	 */
	public function refuse($status, $code, $retry_after = null, $element = null)
	{
		$error = array('kod' => $code, 'komunikat' => 'Odmowa (test).');
		if ($retry_after !== null)
		{
			$error['ponow_za_s'] = $retry_after;
		}
		if ($element !== null)
		{
			$error['element'] = $element;
		}
		$this->script[] = array('status' => $status, 'body' => json_encode(array('blad' => $error)));
	}

	/**
	 * Requests to one of the gateway's routes, decoded.
	 *
	 * @param string $path The route, e.g. `/api/v1/b2b/zgloszenia`.
	 * @return array<int,array{request:array,body:array<string,mixed>}> In the order sent.
	 */
	public function to($path)
	{
		$found = array();
		foreach ($this->requests as $request)
		{
			if (substr($request['url'], -strlen($path)) === $path)
			{
				$found[] = array('request' => $request, 'body' => json_decode($request['body'], true));
			}
		}
		return $found;
	}

	/**
	 * Scripts a bare answer (a status and a JSON body).
	 *
	 * @param int                 $status
	 * @param array<string,mixed> $body
	 * @return void
	 */
	public function answer($status, array $body)
	{
		$this->script[] = array('status' => $status, 'body' => json_encode($body));
	}

	/**
	 * The items of a recorded request.
	 *
	 * @param int $index
	 * @return array<int,array<string,mixed>>
	 */
	public function items($index)
	{
		return json_decode($this->requests[$index]['body'], true)['elementy'];
	}
}
